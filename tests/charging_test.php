<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_aispeakwrite;

use mod_aispeakwrite\local\credentials;
use mod_aispeakwrite\local\marker;
use mod_aispeakwrite\local\operation;
use mod_aispeakwrite\local\remote;
use mod_aispeakwrite\local\submissions;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_aispeakwrite\local\marker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_aispeakwrite\local\operation::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_aispeakwrite\local\remote::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_aispeakwrite\task\cleanup::class)]
/**
 * Tests the paid marking flow: one credit per delivered marking, never charged twice.
 *
 * @package    mod_aispeakwrite
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_aispeakwrite\local\marker
 * @covers     \mod_aispeakwrite\local\operation
 * @covers     \mod_aispeakwrite\local\remote
 * @covers     \mod_aispeakwrite\task\cleanup
 */
final class charging_test extends \advanced_testcase {
    /** @var array Requests the fake LMS Labs received. */
    private array $calls = [];

    /** @var array Answers the fake LMS Labs gives, in order. */
    private array $answers = [];

    /** @var string A learner answer long enough to be marked. */
    private const TEXT = "Lieber Tim,\nvielen Dank für den Einladung. Natürlich ich kommen gern zu deiner Party am Samstag. " .
        "Herzlichen Glückwunsch zu dein Geburtstag. Ich bringe einen Kuchen mit. Bis bald, Justus";

    protected function tearDown(): void {
        remote::$transport = null;
        remote::$sleeper = null;
        credentials::$central = null;
        parent::tearDown();
    }

    /**
     * Sets up an activity, a task and a learner, and installs the fake LMS Labs.
     *
     * @param array $settings activity settings
     * @return array [instance, task, user, context]
     */
    private function setup_activity(array $settings = []): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/aispeakwrite/lib.php');
        $this->resetAfterTest();
        credentials::$central = fn() => null;
        set_config('lmslabssiteid', 'site-1', 'mod_aispeakwrite');
        set_config('lmslabsapikey', 'key-secret', 'mod_aispeakwrite');
        set_config('schooltips', 'Satzanfang: Nicht mit ich beginnen. | Am Samstag komme ich.', 'mod_aispeakwrite');
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol(
            $course,
            'student',
            ['firstname' => 'Justus', 'email' => 'justus@example.com']
        );
        $module = $this->getDataGenerator()->create_module('aispeakwrite', ['course' => $course->id] + $settings);
        $instance = $DB->get_record('aispeakwrite', ['id' => $module->id]);
        $task = $this->getDataGenerator()->get_plugin_generator('mod_aispeakwrite')->create_task(
            ['aispeakwriteid' => $instance->id]
        );
        $context = \context_module::instance($module->cmid);
        remote::$transport = function ($url, $headers, $body) {
            $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
            $answer = array_shift($this->answers);
            if ($answer instanceof \Throwable) {
                throw $answer;
            }
            return $answer;
        };
        return [$instance, $task, $user, $context];
    }

    /**
     * A delivered marking.
     *
     * @param int $credits
     * @return array
     */
    private function delivered(int $credits = 1): array {
        return [200, json_encode(
            ['requestId' => 'r1', 'creditsCharged' => $credits, 'result' => [
                'summary' => 'Good.',
                'criteria' => ['task' => ['atg' => 9, 'telc' => 9], 'communication' => ['atg' => 9, 'telc' => 15],
                    'form' => ['atg' => 3, 'telc' => 9]],
                'points' => [['id' => 'p3', 'status' => 'covered']],
                'marks' => [['type' => 'error', 'text' => 'den Einladung', 'correction' => 'die Einladung',
                    'ruleId' => 'grammar:article']],
                'ruleHits' => [['ruleId' => 'tip:satzanfang', 'ok' => false]],
            ]]
        )];
    }

    /**
     * A draft with the test answer.
     *
     * @param \stdClass $instance
     * @param \stdClass $task
     * @param \stdClass $user
     * @return \stdClass
     */
    private function draft(\stdClass $instance, \stdClass $task, \stdClass $user): \stdClass {
        $sub = submissions::open_draft($instance, $task, (int)$user->id);
        submissions::save($sub, self::TEXT, '');
        return submissions::get((int)$sub->id, (int)$instance->id);
    }

    /**
     * One delivered marking: stored, charged once, grade and memory updated, and no personal details sent.
     */
    public function test_delivered(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [$this->delivered()];
        $sink = $this->redirectEvents();
        $marked = marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);

        $this->assertSame('marked', $marked->status);
        $this->assertSame(21, (int)$marked->score);
        $this->assertSame(33, (int)$marked->examscore);
        $this->assertSame('think', $marked->fbmode);
        $this->assertCount(1, $this->calls);
        $this->assertSame(remote::HOST . remote::MARK, $this->calls[0]['url']);
        $this->assertContains('X-API-Key: key-secret', $this->calls[0]['headers']);
        $body = json_decode($this->calls[0]['body'], true);
        $this->assertSame('marking:1', $body['tips'][0]['id']);
        $this->assertSame('tip:satzanfang', $body['tips'][1]['id']);
        $this->assertSame(self::TEXT, $body['answer']['text']);
        $this->assertStringNotContainsString('justus@example.com', $this->calls[0]['body']);
        $this->assertStringNotContainsString('key-secret', $this->calls[0]['body']);

        $op = $DB->get_record('aispeakwrite_op', ['itemid' => $marked->id]);
        $this->assertSame('complete', $op->state);
        $this->assertSame(1, (int)$op->credits);
        $this->assertSame('', (string)$op->body);

        $memory = $DB->get_records_menu('aispeakwrite_memory', ['userid' => $user->id], '', 'patternkey, recent');
        $this->assertSame('0', $memory['tip:satzanfang']);
        $this->assertSame('0', $memory['grammar:article']);
        $this->assertSame('1', $memory['content:points']);

        $grades = aispeakwrite_get_user_grades($instance, (int)$user->id);
        $this->assertEqualsWithDelta(46.67, (float)$grades[$user->id]->rawgrade, 0.01);
        $events = array_filter($sink->get_events(), fn($e) => $e instanceof \mod_aispeakwrite\event\submission_marked);
        $this->assertCount(1, $events);
    }

    /**
     * The same text submitted again gets the stored result and is not sent or charged again.
     */
    public function test_identical_text_not_charged(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity(['correctionmode' => 'think']);
        $this->answers = [$this->delivered()];
        $first = marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);
        $again = marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);
        $this->assertSame((int)$first->id, (int)$again->id);
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, $DB->count_records('aispeakwrite_op'));
    }

    /**
     * A refusal charges nothing, returns the answer to a draft, and the next try is a new request.
     */
    public function test_refused_not_charged(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [[402, json_encode(['error' => ['code' => 'INSUFFICIENT_CREDITS']])], $this->delivered()];
        $sub = $this->draft($instance, $task, $user);
        try {
            marker::mark($instance, $task, $sub, $context);
            $this->fail('Expected a refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('remoterefused_insufficient_credits', $e->errorcode);
        }
        $this->assertSame('draft', $DB->get_field('aispeakwrite_sub', 'status', ['id' => $sub->id]));
        $op = $DB->get_record('aispeakwrite_op', ['itemid' => $sub->id]);
        $this->assertSame('failed', $op->state);
        $this->assertSame(0, (int)$op->credits);

        $marked = marker::mark($instance, $task, submissions::get((int)$sub->id, (int)$instance->id), $context);
        $this->assertSame('marked', $marked->status);
        $keys = array_map(fn($c) => array_values(preg_grep('/^Idempotency-Key:/', $c['headers']))[0], $this->calls);
        $this->assertNotEquals($keys[0], $keys[1]);
    }

    /**
     * LMS Labs is still working (202): Moodle waits and asks again with the same key and body until the result is
     * ready, so the learner gets feedback in one click and is charged once.
     */
    public function test_pending_is_collected_without_a_second_click(): void {
        [$instance, $task, $user, $context] = $this->setup_activity();
        $waits = [];
        remote::$sleeper = function (int $s) use (&$waits) {
            $waits[] = $s;
        };
        $pending = [202, json_encode(['status' => 'pending']), [], ['retry-after' => '4']];
        $this->answers = [$pending, $pending, $this->delivered()];
        $marked = marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);
        remote::$sleeper = null;
        $this->assertSame('marked', $marked->status);
        $this->assertCount(3, $this->calls);
        $this->assertSame([4, 4], $waits);
        $key = fn($h) => array_values(array_filter($h, fn($l) => str_starts_with($l, 'Idempotency-Key:')));
        foreach ([1, 2] as $i) {
            $this->assertSame($this->calls[0]['body'], $this->calls[$i]['body']);
            $this->assertSame($key($this->calls[0]['headers']), $key($this->calls[$i]['headers']));
        }
    }

    /**
     * A site that hasn't switched the plugin on yet: Moodle switches it on (free) and resends the same request once.
     */
    public function test_not_switched_on_unlocks_and_resends(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [
            [403, json_encode(['error' => ['code' => 'NO_ENTITLEMENT']])],
            [200, json_encode(['unlocked' => true])],
            $this->delivered(),
        ];
        $marked = marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);
        $this->assertSame('marked', $marked->status);
        $this->assertCount(3, $this->calls);
        $this->assertStringEndsWith(remote::UNLOCK, $this->calls[1]['url']);
        $unlock = json_decode($this->calls[1]['body'], true);
        $this->assertSame(['pluginId' => 'aispeakwrite', 'siteId' => 'site-1', 'apiKey' => 'key-secret'], $unlock);
        // The resend is the same request: same route, same body, same Idempotency-Key.
        $this->assertSame($this->calls[0]['url'], $this->calls[2]['url']);
        $this->assertSame($this->calls[0]['body'], $this->calls[2]['body']);
        $key = fn($h) => array_values(array_filter($h, fn($l) => str_starts_with($l, 'Idempotency-Key:')));
        $this->assertSame($key($this->calls[0]['headers']), $key($this->calls[2]['headers']));
        $this->assertNotEmpty(get_config('mod_aispeakwrite', 'unlocked'));
        $this->assertSame(1, $DB->count_records('aispeakwrite_op'));
    }

    /**
     * When switching on fails, the learner gets the "not switched on" message, and Moodle waits ten minutes before
     * trying to switch on again. A 402 (no credits) never tries to switch on.
     */
    public function test_switch_on_fails_and_waits(): void {
        [$instance, $task, $user, $context] = $this->setup_activity();
        $refused = [403, json_encode(['error' => ['code' => 'NO_ENTITLEMENT']])];
        $this->answers = [$refused, [400, json_encode(['error' => 'UNKNOWN_PLUGIN'])]];
        $sub = $this->draft($instance, $task, $user);
        try {
            marker::mark($instance, $task, $sub, $context);
            $this->fail('Expected a refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('remoterefused_no_entitlement', $e->errorcode);
        }
        $this->assertDebuggingCalled();
        $this->assertCount(2, $this->calls);
        $this->answers = [$refused];
        $this->calls = [];
        try {
            marker::mark($instance, $task, submissions::get((int)$sub->id, (int)$instance->id), $context);
        } catch (\moodle_exception $e) {
            $this->assertSame('remoterefused_no_entitlement', $e->errorcode);
        }
        $this->assertCount(1, $this->calls, 'No second switch-on within ten minutes');
        $this->answers = [[402, json_encode(['error' => ['code' => 'INSUFFICIENT_CREDITS']])]];
        $this->calls = [];
        set_config('unlocktried', 0, 'mod_aispeakwrite');
        try {
            marker::mark($instance, $task, submissions::get((int)$sub->id, (int)$instance->id), $context);
        } catch (\moodle_exception $e) {
            $this->assertSame('remoterefused_insufficient_credits', $e->errorcode);
        }
        $this->assertCount(1, $this->calls);
    }

    /**
     * No definite answer keeps the request pending; trying again sends the same key and the same body.
     */
    public function test_uncertain_retries_same_key(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [new \moodle_exception('remoteuncertain', 'mod_aispeakwrite'), [500, '{}'], $this->delivered()];
        $sub = $this->draft($instance, $task, $user);
        foreach ([1, 2] as $try) {
            try {
                marker::mark($instance, $task, submissions::get((int)$sub->id, (int)$instance->id), $context);
                $this->fail('Expected no definite answer');
            } catch (\moodle_exception $e) {
                $this->assertSame('remoteuncertain', $e->errorcode);
            }
            $this->assertSame('pending', $DB->get_field('aispeakwrite_sub', 'status', ['id' => $sub->id]));
        }
        $marked = marker::mark($instance, $task, submissions::get((int)$sub->id, (int)$instance->id), $context);
        $this->assertSame('marked', $marked->status);
        $this->assertCount(3, $this->calls);
        $keys = array_map(fn($c) => array_values(preg_grep('/^Idempotency-Key:/', $c['headers']))[0], $this->calls);
        $this->assertCount(1, array_unique($keys));
        $this->assertCount(1, array_unique(array_column($this->calls, 'body')));
        $this->assertSame(1, $DB->count_records('aispeakwrite_op'));
    }

    /**
     * A marking with no result can be cancelled after a few minutes; the text stays and the next try is a new request.
     */
    public function test_stuck_marking_can_be_cancelled(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [new \moodle_exception('remoteuncertain', 'mod_aispeakwrite'), $this->delivered()];
        $sub = $this->draft($instance, $task, $user);
        try {
            marker::mark($instance, $task, $sub, $context);
            $this->fail('Expected no definite answer');
        } catch (\moodle_exception $e) {
            $this->assertSame('remoteuncertain', $e->errorcode);
        }
        $sub = submissions::get((int)$sub->id, (int)$instance->id);
        $this->assertSame('pending', $sub->status);

        // Not yet: the marking only just started.
        $this->assertFalse(operation::cancellable($sub));

        // Three minutes later it can be cancelled.
        $DB->set_field('aispeakwrite_op', 'timecreated', time() - operation::STALE - 1, ['itemid' => $sub->id]);
        $this->assertTrue(operation::cancellable($sub));
        $this->assertSame(1, operation::release_submission((int)$sub->id));

        $sub = submissions::get((int)$sub->id, (int)$instance->id);
        $this->assertSame('draft', $sub->status);
        $this->assertSame(self::TEXT, $sub->content);
        $op = $DB->get_record('aispeakwrite_op', ['itemid' => $sub->id]);
        $this->assertSame('expired', $op->state);
        $this->assertSame('', (string)$op->body);

        // Submitting again sends a new request, which is delivered.
        $marked = marker::mark($instance, $task, $sub, $context);
        $this->assertSame('marked', $marked->status);
        $keys = array_map(fn($c) => array_values(preg_grep('/^Idempotency-Key:/', $c['headers']))[0], $this->calls);
        $this->assertCount(2, array_unique($keys));
    }

    /**
     * The clean-up task ends requests with no result after 30 minutes and gives the learner their draft back.
     */
    public function test_cleanup_releases_stuck_marking(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [new \moodle_exception('remoteuncertain', 'mod_aispeakwrite')];
        $sub = $this->draft($instance, $task, $user);
        try {
            marker::mark($instance, $task, $sub, $context);
        } catch (\moodle_exception $e) {
            $this->assertSame('remoteuncertain', $e->errorcode);
        }
        $task1 = new \mod_aispeakwrite\task\cleanup();
        ob_start();
        $task1->execute();
        ob_end_clean();
        $this->assertSame('pending', $DB->get_field('aispeakwrite_sub', 'status', ['id' => $sub->id]));

        $DB->set_field('aispeakwrite_op', 'timecreated', time() - \mod_aispeakwrite\task\cleanup::MAXAGE - 1);
        ob_start();
        $task1->execute();
        ob_end_clean();
        $this->assertSame('draft', $DB->get_field('aispeakwrite_sub', 'status', ['id' => $sub->id]));
        $this->assertSame('expired', $DB->get_field('aispeakwrite_op', 'state', ['itemid' => $sub->id]));
    }

    /**
     * The daily limit stops a marking before anything is sent.
     */
    public function test_daily_limit(): void {
        [$instance, $task, $user, $context] = $this->setup_activity(['dailylimit' => 1, 'correctionmode' => 'think']);
        $this->answers = [$this->delivered()];
        marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);
        $sub = $this->draft($instance, $task, $user);
        submissions::save($sub, self::TEXT . ' Noch ein Satz.', '');
        $this->expectExceptionMessage(get_string('dailylimitreached', 'mod_aispeakwrite'));
        try {
            marker::mark($instance, $task, submissions::get((int)$sub->id, (int)$instance->id), $context);
        } finally {
            $this->assertCount(1, $this->calls);
        }
    }

    /**
     * A text that is too short is never sent.
     */
    public function test_too_short_not_sent(): void {
        [$instance, $task, $user, $context] = $this->setup_activity();
        $sub = submissions::open_draft($instance, $task, (int)$user->id);
        submissions::save($sub, 'Lieber Tim, ja.', '');
        try {
            marker::mark($instance, $task, submissions::get((int)$sub->id, (int)$instance->id), $context);
            $this->fail('Expected too short');
        } catch (\moodle_exception $e) {
            $this->assertSame('tooshort', $e->errorcode);
        }
        $this->assertCount(0, $this->calls);
    }

    /**
     * A delivered but unusable result is recorded as charged and the answer can be submitted again.
     */
    public function test_unusable_result(): void {
        global $DB;
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [[200, json_encode(['creditsCharged' => 1, 'result' => ['summary' => 'no criteria']])]];
        $sub = $this->draft($instance, $task, $user);
        try {
            marker::mark($instance, $task, $sub, $context);
            $this->fail('Expected unusable');
        } catch (\moodle_exception $e) {
            $this->assertSame('unusableresult', $e->errorcode);
        }
        $this->assertSame('failed', $DB->get_field('aispeakwrite_sub', 'status', ['id' => $sub->id]));
        $this->assertSame('complete', $DB->get_field('aispeakwrite_op', 'state', ['itemid' => $sub->id]));
    }

    /**
     * Without credentials nothing is sent.
     */
    public function test_no_credentials(): void {
        [$instance, $task, $user, $context] = $this->setup_activity();
        set_config('lmslabsapikey', '', 'mod_aispeakwrite');
        try {
            marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);
            $this->fail('Expected missing credentials');
        } catch (\moodle_exception $e) {
            $this->assertSame('lmslabscredentialsmissing', $e->errorcode);
        }
        $this->assertCount(0, $this->calls);
    }

    /**
     * Two-step mode: the rewrite is marked in Explain mode and sends the previous text.
     */
    public function test_rewrite_explain(): void {
        [$instance, $task, $user, $context] = $this->setup_activity();
        $this->answers = [$this->delivered(), $this->delivered()];
        marker::mark($instance, $task, $this->draft($instance, $task, $user), $context);
        $second = submissions::open_draft($instance, $task, (int)$user->id);
        $this->assertSame(2, (int)$second->attempt);
        $this->assertSame('explain', $second->fbmode);
        $this->assertSame(self::TEXT, $second->content);
        submissions::save($second, self::TEXT . ' Soll ich etwas mitbringen?', '');
        marker::mark($instance, $task, submissions::get((int)$second->id, (int)$instance->id), $context);
        $body = json_decode($this->calls[1]['body'], true);
        $this->assertSame('explain', $body['mode']);
        $this->assertSame(self::TEXT, $body['answer']['previousText']);
        $this->assertSame(2, $body['draft']);
    }
}
