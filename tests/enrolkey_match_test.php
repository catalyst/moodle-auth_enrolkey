<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests that an enrolment key only matches exactly.
 *
 * @package    auth_enrolkey
 * @copyright  2026 FINDER Akademie
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace auth_enrolkey;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/auth/enrolkey/auth.php');

/**
 * Tests that an enrolment key only matches exactly.
 *
 * On MySQL and MariaDB a plain SQL '=' usually ignores case and trailing spaces. The plugin must still compare
 * keys exactly, as enrol_self does.
 *
 * @package    auth_enrolkey
 * @copyright  2026 FINDER Akademie
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class enrolkey_match_test extends \advanced_testcase {
    /**
     * Enables the self enrolment instance of a course with the given key.
     *
     * @param \stdClass $course The course.
     * @param string $key The enrolment key.
     * @param bool $groupkeys Whether group enrolment keys are used.
     * @return \stdClass The enrolment instance.
     */
    private function set_self_enrol_key(\stdClass $course, string $key, bool $groupkeys = false): \stdClass {
        global $DB;

        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self'], '*', MUST_EXIST);
        $instance->password = $key;
        $instance->customint1 = $groupkeys ? 1 : 0;
        $instance->status = ENROL_INSTANCE_ENABLED;
        $DB->update_record('enrol', $instance);
        return $instance;
    }

    /**
     * Returns the ids of the instances that match a key.
     *
     * @param string $key The key.
     * @return int[] The enrolment instance ids, sorted.
     */
    private function matching_ids(string $key): array {
        global $DB;

        $ids = array_map(function ($instance) {
            return (int) $instance->id;
        }, utility::get_enrol_plugins($DB, $key));
        sort($ids);
        return $ids;
    }

    /**
     * Course and group keys match only if case and spaces are the same.
     *
     * @covers \auth_enrolkey\utility::get_enrol_plugins
     */
    public function test_get_enrol_plugins_matches_exactly(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $upper = $this->set_self_enrol_key($generator->create_course(), 'Kurs2027');
        $lower = $this->set_self_enrol_key($generator->create_course(), 'kurs2027');
        $plain = $this->set_self_enrol_key($generator->create_course(), 'abc');
        $groupcourse = $generator->create_course();
        $group = $this->set_self_enrol_key($groupcourse, 'coursekey', true);
        $generator->create_group(['courseid' => $groupcourse->id, 'enrolmentkey' => 'Group1']);
        // Core's group form would refuse this key as a duplicate under a padding collation, a web service does not.
        $generator->create_group(['courseid' => $groupcourse->id, 'enrolmentkey' => 'Group1 ']);

        $this->assertSame([(int) $upper->id], $this->matching_ids('Kurs2027'));
        $this->assertSame([(int) $lower->id], $this->matching_ids('kurs2027'));
        $this->assertSame([], $this->matching_ids('KURS2027'));
        $this->assertSame([(int) $plain->id], $this->matching_ids('abc'));
        $this->assertSame([], $this->matching_ids('abc '));
        $this->assertSame([], $this->matching_ids('ABC'));
        $this->assertSame([(int) $group->id], $this->matching_ids('Group1'));
        $this->assertSame([], $this->matching_ids('group1'));
        $this->assertSame([(int) $group->id], $this->matching_ids('Group1 '));
        $this->assertSame([], $this->matching_ids('Group1  '));
    }

    /**
     * Signing up with one key enrols the user only in the course with exactly that key.
     *
     * @covers \auth_plugin_enrolkey::enrol_user
     */
    public function test_enrol_user_uses_exact_key(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $user = $generator->create_user();
        $this->setUser($user);

        $upper = $this->set_self_enrol_key($generator->create_course(), 'Kurs2027');
        $lower = $this->set_self_enrol_key($generator->create_course(), 'kurs2027');

        [$enrolids, $errors] = get_auth_plugin('enrolkey')->enrol_user('kurs2027', false);

        $this->assertSame([], $errors);
        $this->assertEquals([$lower->id], $enrolids);
        $this->assertTrue($DB->record_exists('user_enrolments', ['userid' => $user->id, 'enrolid' => $lower->id]));
        $this->assertFalse($DB->record_exists('user_enrolments', ['userid' => $user->id, 'enrolid' => $upper->id]));
    }

    /**
     * The signup form rejects a key that differs from the course key in case or trailing spaces.
     *
     * @covers \auth_enrolkey\form\enrolkey_signup_form::validation
     */
    public function test_signup_form_rejects_inexact_key(): void {
        $this->resetAfterTest();
        set_config('registerauth', 'enrolkey');
        set_config('tokenrequired', 1, 'auth_enrolkey');
        set_config('recaptcha', 0, 'auth_enrolkey');
        $this->set_self_enrol_key($this->getDataGenerator()->create_course(), 'Kurs2027');

        $form = new \auth_enrolkey\form\enrolkey_signup_form(null, null, 'post', '', ['autocomplete' => 'on']);
        $data = [
            'username' => 'exactkey',
            'password' => 'Passw0rd!Passw0rd!',
            'email' => 'exactkey@example.com',
            'email2' => 'exactkey@example.com',
            'firstname' => 'Exact',
            'lastname' => 'Key',
            'city' => 'Berlin',
            'country' => 'DE',
        ];

        $this->assertArrayNotHasKey('signup_token', $form->validation($data + ['signup_token' => 'Kurs2027'], []));
        foreach (['kurs2027', 'KURS2027', 'Kurs2027 '] as $token) {
            $errors = $form->validation($data + ['signup_token' => $token], []);
            $this->assertSame(get_string('signup_token_invalid', 'auth_enrolkey'), $errors['signup_token'] ?? null, $token);
        }
    }

    /**
     * The unsuspend form rejects a key that differs from the course key in case.
     *
     * @covers \auth_enrolkey\form\unsuspend_form::validation
     */
    public function test_unsuspend_form_rejects_inexact_key(): void {
        $this->resetAfterTest();
        $this->set_self_enrol_key($this->getDataGenerator()->create_course(), 'Kurs2027');

        $form = new \auth_enrolkey\form\unsuspend_form();
        $data = [
            'username' => 'exactkey',
            'password' => 'Passw0rd!Passw0rd!',
            'email' => 'exactkey@example.com',
            'email2' => 'exactkey@example.com',
        ];

        $errors = $form->validation($data + ['signup_token' => 'kurs2027'], []);
        $this->assertSame(get_string('signup_token_invalid', 'auth_enrolkey'), $errors['signup_token'] ?? null);
    }
}
