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
 * Authentication Plugin: Enrolment key based self-registration.
 *
 * @package    auth_enrolkey
 * @copyright  2016 Nicholas Hoobin (nicholashoobin@catalyst-au.net)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

require_once($CFG->libdir . '/authlib.php');

use auth_enrolkey\utility;

// If totara cohort lib exists, import it.
if (file_exists($CFG->dirroot . '/totara/cohort/lib.php')) {
    require_once($CFG->dirroot . '/totara/cohort/lib.php');
}

/**
 * Enrolment key based self-registration.
 * @copyright  2016 Nicholas Hoobin (nicholashoobin@catalyst-au.net)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class auth_plugin_enrolkey extends auth_plugin_base {
    /**
     * Constructor.
     */
    public function __construct() {
        $this->authtype = 'enrolkey';
        $this->config = get_config('auth_enrolkey');
    }

    /**
     * Returns true if the username and password work and false if they are
     * wrong or don't exist.
     *
     * @param string $username The username
     * @param string $password The password
     * @return bool Authentication success or failure.
     */
    public function user_login($username, $password) {
        global $CFG, $DB;
        if ($user = $DB->get_record('user', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id])) {
            return validate_internal_user_password($user, $password);
        }

        return false;
    }

    /**
     * Moodle hook 'pre_user_login_hook'.
     *
     * @param object $user
     * @throws coding_exception
     */
    public function pre_user_login_hook(&$user) {
        if (!get_config('auth_enrolkey', 'unsuspendaccounts')) {
            // The option to unsuspend is not enabled. Do not redirect.
            return;
        }

        // Password is passed via the login.php page.
        $password = optional_param('password', '', PARAM_RAW);
        $valid = validate_internal_user_password($user, $password);

        if ($user->auth != $this->authtype) {
            return;
        }

        if (!empty($user->suspended)) {
            $failurereason = AUTH_LOGIN_SUSPENDED;

            // Trigger login failed event.
            $event = \core\event\user_login_failed::create([
                'userid' => $user->id,
                'other' => ['username' => $user->username, 'reason' => $failurereason],
            ]);
            $event->trigger();

            // Oh no. This user is suspended, but the password is all good. Lets take them to a self un-suspend page.
            if ($valid) {
                redirect(new moodle_url('/auth/enrolkey/unsuspend.php'));
            }
        }
    }

    /**
     * Method for changing password in the system
     * @param stdClass $user
     * @param string $newpassword
     * @return bool
     */
    public function user_update_password($user, $newpassword) {
        $user = get_complete_user_data('id', $user->id);
        return update_internal_user_password($user, $newpassword);
    }

    /**
     * Adds this authentication method to the self registration list.
     *
     */
    public function can_signup() {
        return true;
    }

    /**
     * Returns true if this authentication plugin can change the user's
     * password.
     *
     * @return bool
     */
    public function can_change_password() {
        return true;
    }

    /**
     * Returns true if the user can reset their password.
     *
     * @return bool
     */
    public function can_reset_password() {
        return true;
    }

    /**
     * Sign up a new user ready for confirmation.
     * Password is passed in plaintext.
     * @param object $user
     * @param bool $notify
     * @throws coding_exception
     * @throws dml_exception
     * @throws moodle_exception
     */
    public function user_signup($user, $notify = true) {
        global $CFG, $DB, $SESSION, $USER, $PAGE, $OUTPUT;
        require_once($CFG->dirroot . '/user/profile/lib.php');
        require_once($CFG->dirroot . '/user/lib.php');
        require_once($CFG->dirroot . '/enrol/self/lib.php');

        $user->password = hash_internal_user_password($user->password);

        // These are currently not present in the user object.
        $user->currentlogin = time();
        $user->picture = 0;
        $user->imagealt = 0;
        $user->deleted = 0;
        $emailconfirmation = get_config('auth_enrolkey', 'emailconfirmation');
        // Default setting confirmation not required.
        $user->policyagreed = 1;
        $user->confirmed = 1;
        if ('1' === $emailconfirmation) {
            // No access until account confirmed via email.
            $user->policyagreed = 0;
            $user->confirmed = 0;
        } else if ('2' === $emailconfirmation) {
            // Access to course, but confirmation required before next login attempt.
            $user->confirmed = 0;
        }
        $user->lastip = getremoteaddr();
        $user->id = utility::create_user($user, false, false);

        // Save any custom profile field information.
        profile_save_data($user);

        // Trigger event.
        \core\event\user_created::create_from_userid($user->id)->trigger();
        if ($notify) {
            if (!send_confirmation_email($user)) {
                // TODO make this more resilient? Email shouldn't be critical here.
                throw new \moodle_exception('noemail', 'auth_enrolkey');
            }
        }

        if (PHPUNIT_TEST) {
            $USER->username = $user->username;
            $USER->id = $user->id;
            $USER->email = $user->email;
        } else {
            complete_user_login($user);
        }
        $USER->loggedin = true;
        $USER->site = $CFG->wwwroot;
        set_moodle_cookie($USER->username);
        [$availableenrolids, $errors] = $this->enrol_user((string) ($user->signup_token ?? ''), $notify);
        if (!$notify) {
            return;
        }

        // Enrolment errors, for example a full course or an enrolment that has not started yet.
        $errormessages = [];
        foreach ($errors as $courseid => $errmsg) {
            $course = get_course($courseid);
            $errormessages[] = get_string('errorenrolling', 'auth_enrolkey', ['course' => $course->fullname, 'err' => $errmsg]);
        }

        // Confirmation is required whether or not the key matched a course. Otherwise a signup without a key
        // (key not required) or with a key whose enrolment failed would leave the unconfirmed user logged in.
        // The confirmation page ends the session, so it shows the enrolment errors itself.
        if ($user->confirmed === 0 && $user->policyagreed === 0) {
            $this->email_confirmation($user->email, $errormessages);
        }

        // If there were errors detected, output on target page.
        foreach ($errormessages as $message) {
            \core\notification::error($message);
        }

        // New Enrolkey hook, if configured will redirect the user based on the enrolkey used.
        \auth_enrolkey\persistent\enrolkey_redirect_mapping::redirect_during_signup($availableenrolids);

        // If no courses found (empty key) go to dashboard.
        if (empty($availableenrolids)) {
            redirect(new moodle_url('/my/'));
        } else {
            redirect(new moodle_url("/auth/enrolkey/view.php", ['ids' => implode(',', $availableenrolids)]));
        }
    }

    /**
     * Enrols a $USER with valid a $enrolkey
     * @param string $enrolkey
     * @param bool $notify
     * @return array
     */
    public function enrol_user(string $enrolkey, bool $notify = true): array {
        global $DB, $USER;

        /** @var enrol_self_plugin $enrol */
        $enrol = enrol_get_plugin('self');
        $enrolplugins = $this->get_enrol_plugins($DB, $enrolkey);
        $availableenrolids = [];
        $errors = [];
        foreach ($enrolplugins as $enrolplugin) {
            if ($enrol->can_self_enrol($enrolplugin) === true) {
                $data = new stdClass();
                $data->enrolpassword = $enrolplugin->enrolmentkey ?? $enrolplugin->password;
                $enrol->enrol_self($enrolplugin, $data);
                $availableenrolids[] = $enrolplugin->id;
            } else {
                // Store error to output.
                $errors[$enrolplugin->courseid] = $enrol->can_self_enrol($enrolplugin);
            }
        }

        if (!empty($availableenrolids)) {
            utility::update_user($USER, $availableenrolids);
        }

        return [$availableenrolids, $errors];
    }

    /**
     * Prints helpful instructions in login/index.php
     */
    public function loginpage_hook() {
        global $CFG;

        if ($CFG->registerauth == $this->authtype && empty($CFG->auth_instructions)) {
            $url = '/login/signup.php';
            $CFG->auth_instructions = get_string('signup_auth_instructions', 'auth_enrolkey', $url);
        }
    }

    /**
     * Returns true if plugin allows confirming of new users.
     *
     * @return bool
     */
    public function can_confirm() {
        return true;
    }

    /**
     * Confirm the new user as registered.
     *
     * @param string $username
     * @param string $confirmsecret
     */
    public function user_confirm($username, $confirmsecret) {
        global $DB;
        $user = get_complete_user_data('username', $username);

        if (!empty($user)) {
            if ($user->auth != $this->authtype) {
                return AUTH_CONFIRM_ERROR;
            } else if ($user->secret === $confirmsecret && $user->confirmed) {
                return AUTH_CONFIRM_ALREADY;
            } else if ($user->secret === $confirmsecret) {
                // They have provided the secret key to get in.
                $DB->set_field('user', 'confirmed', 1, ['id' => $user->id]);
                return AUTH_CONFIRM_OK;
            }
        } else {
            return AUTH_CONFIRM_ERROR;
        }
    }

    /**
     * Returns true if plugin can be manually set.
     *
     * @return bool
     */
    public function can_be_manually_set() {
        return true;
    }

    /**
     * Return a form to capture user details for account creation.
     * This is used in /login/signup.php.
     * @return moodle_form A form which edits a record from the user table.
     */
    public function signup_form() {
        return new \auth_enrolkey\form\enrolkey_signup_form(null, null, 'post', '', ['autocomplete' => 'on']);
    }

    /**
     * Returns user to a logout page with notice for email confirmation.
     *
     * @param string $email
     * @param string[] $errormessages Enrolment errors to show on the page.
     * @throws coding_exception
     */
    protected function email_confirmation(string $email = '', array $errormessages = []) {
        global $PAGE, $OUTPUT, $CFG, $USER;
        require_logout();
        $emailconfirm = get_string('emailconfirm');
        $PAGE->navbar->add($emailconfirm);
        $PAGE->set_title($emailconfirm);
        $PAGE->set_heading($PAGE->course->fullname);
        echo $OUTPUT->header();
        foreach ($errormessages as $message) {
            echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_ERROR);
        }
        $email = $USER->email ?? $email;
        notice(get_string('emailconfirmsent', '', $email), "$CFG->wwwroot/index.php");
    }

    /**
     * Obtains a list of enrolment plugins which use the enrolkey.
     *
     * @param moodle_database $db
     * @param string $enrolkey
     * @return array
     */
    private function get_enrol_plugins(moodle_database $db, string $enrolkey): array {
        return utility::get_enrol_plugins($db, $enrolkey);
    }
}
