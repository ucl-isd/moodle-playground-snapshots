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
 * Lists what scrub-snapshot.php clears, randomises, deletes or replaces.
 *
 * - Password settings are found automatically, so there is no need to list them explicitly.
 * - A setting entry is [plugin, name], and the plugin 'core' means the config table.
 * - A % at the end of a name is a wildcard, so application_key% covers application_key1, application_key2 and so on.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

return [
    'clear_settings' => [
        // Paths to server programs and files that do not exist in the playground.
        ['core', 'pathtogs'],
        ['core', 'pathtounoconv'],
        ['core', 'pathtodu'],
        ['core', 'pathtopython'],
        ['core', 'geoip2file'],

        // Password settings missed when moodle hides them.
        // Solr needs the PHP solr extension and Matrix needs communication turned on.
        ['search_solr', 'server_password'],
        ['search_solr', 'ssl_keypassword'],
        ['search_solr', 'alternateserver_password'],
        ['search_solr', 'alternatessl_keypassword'],
        ['communication_matrix', 'matrixaccesstoken'],

        // Secrets in standard moodle that are not declared as passwords.
        ['core', 'recaptchaprivatekey'],
        ['core', 'googlemapkey3'],
        ['core', 'geoipmaxmindlicensekey'],
        ['core', 'geopluginapikey'],
        ['core', 'airnotifieraccesskey'],
        ['mlbackend_python', 'password'],
        ['block_tag_youtube', 'apikey'],
        ['tool_brickfield', 'key'],
        ['tool_brickfield', 'hash'],

        // Repository credentials. moodle saves them under the bare repository name, such as s3, not repository_s3.
        ['s3', 'access_key'],
        ['s3', 'secret_key'],
        ['flickr', 'api_key'],
        ['flickr', 'secret'],
        ['flickr_public', 'api_key'],
        ['merlot', 'licensekey'],
        ['youtube', 'apikey'],

        // Plugin secrets that are not declared as passwords.
        ['tool_objectfs', 'cloudfrontprivatekey'],
        ['tool_objectfs', 's3_key'],
        ['auth_oidc', 'clientprivatekey'],
        ['auth_oidc', 'clientid'],
        ['auth_oidc', 'clientcertpassphrase'],
        ['filter_embedquestion', 'authorizedsecrets'],
        ['block_panopto', 'application_key%'],
        ['local_coursemerchantrpc', 'token'],
        ['qtype_coderunner', 'jobe_apikey'],
        ['qtype_coderunner', 'ideone_password'],
        ['qtype_stack', 'nrwapikey'],
        ['qtype_stack', 'serveruserpass'],
        ['search_elastic', 'apikey'],
        ['search_elastic', 'signingkeyid'],
        ['fileconverter_librelambda', 'api_key'],
        ['assignsubmission_s3', 'key'],
        ['local_sitsgradepush', 'aws_key'],
        ['assignsubmission_maharaws', 'key'],
        ['helixmedia', 'consumer_key'],
        ['zoom', 'clientid'],
        ['tool_ally', 'clientid'],
        ['tool_ally', 'key'],
        ['plagiarism_turnitin', 'plagiarism_turnitin_secretkey'],
        ['local_o365', 'apptokens'],
    ],

    // Salts and secrets that are given new random values.
    // - An entry is [plugin, name, length].
    // - Core entries are always set, and plugin entries only when the setting exists.
    'randomise_settings' => [
        ['core', 'calendar_exportsalt', 60],
        ['core', 'badges_badgesalt', 60],
        ['filter_embedquestion', 'secret', 40],
        ['turnitintooltwo', 'pseudosalt', 60],
        ['plagiarism_turnitin', 'plagiarism_turnitin_pseudosalt', 60],
    ],

    // Secret keys that are deleted, because moodle makes new ones when needed.
    'delete_settings' => [
        ['mnet', 'openssl'],
        ['mnet', 'openssl_history'],
        ['core', 'reposecretkey'],
        ['backup', 'backup_encryptkey'],
    ],

    // LTI signing keys that are replaced with new ones.
    // - moodle only makes them at install.
    // - The LTI pages fail without them.
    // - An entry is [plugin, key id setting, key setting, file, function].
    // - The function makes the new key.
    'replace_keys' => [
        ['mod_lti', 'kid', 'privatekey', 'mod/lti/upgradelib.php', 'mod_lti_verify_private_key'],
        ['enrol_lti', 'lti_13_kid', 'lti_13_privatekey', 'enrol/lti/upgradelib.php', 'enrol_lti_verify_private_key'],
    ],

    // Tables of secrets, sessions and history. Every row is deleted.
    // A table missing from the snapshot stops the scrub.
    'empty_tables' => [
        'logstore_standard_log',
        'config_log',
        'task_log',
        'task_adhoc',
        'sessions',
        'external_tokens',
        'user_password_resets',
        'user_password_history',
        'user_private_key',
        'user_devices',
        'oauth2_access_token',
        'oauth2_refresh_token',
        'oauth2_system_account',
        'badge_backpack_oauth2',
        'mnet_session',
        'lti_access_tokens',
        'enrol_lti_lti2_share_key',
        'enrol_lti_lti2_tool_proxy',
        'enrol_lti_lti2_nonce',
        'tool_mfa_secrets',
        'portfolio_mahara_queue',
        'registration_hubs',
        'messageinbound_datakeys',
        'sms_gateways',
        'payment_gateways',
        'repository_instance_config',
        'portfolio_instance_config',
        'portfolio_instance_user',
        'tool_recyclebin_course',
        'tool_recyclebin_category',
    ],

    // Tables of additional plugins, grouped by plugin. Every row is deleted.
    // - A plugin that is not installed is skipped.
    // - An installed plugin without one of its tables here stops the scrub.
    'empty_plugin_tables' => [
        'auth_oidc' => ['auth_oidc_token', 'auth_oidc_sid', 'auth_oidc_prevlogin', 'auth_oidc_state'],
        'local_o365' => ['local_o365_token'],
        'auth_basic' => ['auth_basic_master_password'],
        'mod_hvp' => ['hvp_auth'],
        'mod_helixmedia' => ['helixmedia_access_tokens', 'helixmedia_mobile'],
        'tool_excimer' => ['tool_excimer_profiles'],
    ],

    // Secret columns that are cleared in every row.
    // - An entry is table => [columns].
    // - A column is set to NULL, or to '' if it cannot be NULL.
    // - A column with a unique index is set to scrubbed-<id> instead.
    // - A table or column missing from the snapshot stops the scrub.
    'clear_columns' => [
        'user' => ['secret'],
        'oauth2_issuer' => ['clientsecret'],
        'auth_oauth2_linked_login' => ['confirmtoken'],
        'repository_instances' => ['password'],
        'badge_backpack' => ['password'],
        'tool_mfa' => ['secret'],
        'enrol_lti_tools' => ['secret'],
        'enrol_lti_users' => ['consumerkey', 'consumersecret'],
        'enrol_lti_lti2_consumer' => ['consumerkey256', 'consumerkey', 'secret'],
        'enrol_lti_deployment' => ['legacyconsumerkey'],
        'lti' => ['password', 'resourcekey', 'servicesalt'],
        'lti_tool_proxies' => ['secret', 'toolproxy'],

        // Passwords in course content and enrolment methods.
        'quiz' => ['password'],
        'quiz_overrides' => ['password'],
        'quizaccess_seb_quizsettings' => ['quitpassword'],
        'lesson' => ['password'],
        'lesson_overrides' => ['password'],
        'bigbluebuttonbn' => ['moderatorpass', 'viewerpass', 'guestpassword'],
        'enrol' => ['password'],
        'course_request' => ['password'],
        'block_rss_client' => ['url'],
    ],

    // Secret columns of additional plugins, grouped by plugin. They are cleared as in clear_columns.
    // - An entry is plugin => [table => [columns]].
    // - A plugin that is not installed is skipped.
    // - An installed plugin without one of these tables or columns stops the scrub.
    'clear_plugin_columns' => [
        'auth_outage' => ['auth_outage' => ['accesskey']],
        'block_panopto' => [
            'block_panopto_foldermap' => ['panopto_app_key'],
            'block_panopto_old_foldermap' => ['panopto_app_key'],
        ],
        'mod_helixmedia' => [
            'helixmedia' => ['servicesalt'],
            'helixmedia_pre' => ['servicesalt'],
        ],
        'assignfeedback_helixfeedback' => ['assignfeedback_helixfeedback' => ['servicesalt']],
        'assignsubmission_helixassign' => ['assignsubmission_helixassign' => ['servicesalt']],
    ],

    // Secrets stored as name and value rows.
    // - An entry is [table, name column, value column, names].
    // - The value is cleared in every row with one of the names.
    'clear_named_values' => [
        ['lti_types_config', 'name', 'value', ['password', 'resourcekey', 'servicesalt']],
    ],

    // File records that are deleted. The files export then leaves those files out.
    // - An entry is [component, file area]. A file area of null means every area of the component.
    'delete_file_areas' => [
        ['tool_recyclebin', null],
        ['backup', null],
        ['user', 'backup'],
        ['tool_dataprivacy', 'export'],
        ['user', 'draft'],
        ['user', 'private'],
    ],

    // User preferences that are deleted. They are account locks, one time codes and access tokens.
    // Deleting the four login preferences unlocks every account.
    'delete_user_preferences' => [
        'login_lockout',
        'login_lockout_secret',
        'login_failed_count',
        'login_failed_last',
        'badges_email_verify_secret',
        'badges_email_verify_address',
        'badges_email_verify_backpackid',
        'repository_flickr_access_token',
        'repository_flickr_access_token_secret',
    ],
];
