<?php
/**
 * Manual check for IA209875-1549: every request to the iLovePDF API must carry
 * the "v" parameter with ILOVE_PDF_API_CLIENT_VERSION (e.g. "ilovepdf-wp.3.1.0").
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/ilovepdf-wp/tests/manual/verify-api-client-version.php
 *
 * It never calls the real API and does not change site data:
 * - SDK task: the SDK start server is pointed to a throwaway PHP built-in server on 127.0.0.1
 *   that records the request. This same file acts as that server's router.
 * - Register, login and account data: a pre_http_request filter records the outgoing request
 *   and aborts it, before the plugin stores anything or redirects.
 *
 * Exits with code 1 if any check fails.
 *
 * @package Ilove_Pdf_WP
 */

// Router mode: running inside the PHP built-in server started by the checks below.
if ( 'cli-server' === PHP_SAPI ) {
    $ilove_pdf_log = getenv( 'ILOVE_PDF_VERIFY_LOG' );

    if ( $ilove_pdf_log ) {
        $ilove_pdf_entry = array(
            'uri'  => $_SERVER['REQUEST_URI'] ?? '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'body' => (string) file_get_contents( 'php://input' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        );
        file_put_contents( $ilove_pdf_log, json_encode( $ilove_pdf_entry ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }

    header( 'Content-Type: application/json' );
    echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
        array(
            'server' => '127.0.0.1',
            'task'   => 'verify-task',
        )
    );
    return;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Pdf_WP\Account\User_Auth;
use Ilove_Pdf_WP\Account\User_Data;
use Ilovepdf\CompressTask;
use Ilovepdf\Ilovepdf;

/**
 * Prints a line to the terminal and, for errors, stops with exit code 1.
 *
 * @param string $message Text to print.
 * @param bool   $fail    Whether to stop the script with a failure.
 */
function ilove_pdf_verify_out( $message, $fail = false ) {
    fwrite( $fail ? STDERR : STDOUT, $message . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

    if ( $fail ) {
        exit( 1 );
    }
}

/**
 * Records a check result and prints it.
 *
 * @param string $label    What is being checked.
 * @param mixed  $actual   Value observed.
 * @param mixed  $expected Value required.
 * @return bool Whether the check passed.
 */
function ilove_pdf_verify_check( $label, $actual, $expected ) {
    $passed = $actual === $expected;

    ilove_pdf_verify_out( sprintf( '[%s] %s: %s', $passed ? 'OK' : 'FAIL', $label, var_export( $actual, true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

    if ( ! $passed ) {
        ilove_pdf_verify_out( sprintf( '       expected: %s', var_export( $expected, true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
    }

    return $passed;
}

/**
 * Runs a plugin action and returns the request it tried to send to the iLovePDF user API.
 *
 * @param callable $action Plugin code that sends the request.
 * @return array{url: string, args: array<string, mixed>}|null The captured request, or null if none was sent.
 * @throws RuntimeException If the action fails for a reason other than the captured request.
 */
function ilove_pdf_verify_capture_user_api_request( callable $action ) {
    $captured = null;

    $filter = function ( $preempt, $args, $url ) use ( &$captured ) {
        if ( 0 !== strpos( $url, User_Auth::$ilove_api_url ) ) {
            return $preempt;
        }

        $captured = array(
            'url'  => $url,
            'args' => $args,
        );

        // Abort before the plugin stores anything or redirects (exit).
        throw new RuntimeException( 'ilove_pdf_verify_captured' );
    };

    add_filter( 'pre_http_request', $filter, 10, 3 );

    try {
        $action();
    } catch ( RuntimeException $e ) {
        if ( 'ilove_pdf_verify_captured' !== $e->getMessage() ) {
            throw $e;
        }
    } finally {
        remove_filter( 'pre_http_request', $filter, 10 );
    }

    return $captured;
}

/**
 * Sends an SDK task start request to a local recording server and returns the "v" it carried.
 *
 * @return string|null The "v" value, or null if the request was not recorded.
 */
function ilove_pdf_verify_sdk_start_request() {
    $log  = (string) tempnam( get_temp_dir(), 'ilove-pdf-verify' );
    $port = wp_rand( 20000, 40000 );

    $server = proc_open(
        array( PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__ ),
        array(
            1 => array( 'file', '/dev/null', 'w' ),
            2 => array( 'file', '/dev/null', 'w' ),
        ),
        $pipes,
        null,
        array( 'ILOVE_PDF_VERIFY_LOG' => $log )
    );

    if ( ! is_resource( $server ) ) {
        ilove_pdf_verify_out( 'Could not start the local PHP server.', true );
    }

    try {
        // Wait up to ~5s for the server to accept connections.
        for ( $i = 0; $i < 50; $i++ ) {
            $socket = @fsockopen( '127.0.0.1', $port ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if ( $socket ) {
                fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                break;
            }
            usleep( 100000 );
        }

        Ilovepdf::setStartServer( 'http://127.0.0.1:' . $port );

        // Dummy keys: the request only reaches the local server.
        new CompressTask( 'project_public_verify', 'secret_key_verify_' . str_repeat( 'x', 32 ) );
    } catch ( Exception $e ) {
        ilove_pdf_verify_out( 'SDK start request failed: ' . $e->getMessage() );
    } finally {
        Ilovepdf::setStartServer( 'https://api.ilovepdf.com' );
        proc_terminate( $server );
        proc_close( $server );
    }

    $lines = file( $log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
    wp_delete_file( $log );

    if ( empty( $lines ) ) {
        return null;
    }

    $entry = json_decode( $lines[0], true );
    parse_str( $entry['body'], $body );

    return isset( $body['v'] ) ? (string) $body['v'] : null;
}

$ilove_pdf_expected = 'ilovepdf-wp.' . ILOVE_PDF_VERSION;
$ilove_pdf_plugin   = dirname( __DIR__, 2 );
$ilove_pdf_results  = array();

ilove_pdf_verify_out( 'Expected "v": ' . $ilove_pdf_expected . PHP_EOL );

// 1. Version constant and its sources stay in sync.
$ilove_pdf_header = get_file_data( $ilove_pdf_plugin . '/ilove-pdf.php', array( 'version' => 'Version' ) );
$ilove_pdf_readme = get_file_data( $ilove_pdf_plugin . '/README.txt', array( 'stable' => 'Stable tag' ) );

$ilove_pdf_results[] = ilove_pdf_verify_check( 'Plugin header "Version"', $ilove_pdf_header['version'], ILOVE_PDF_VERSION );
$ilove_pdf_results[] = ilove_pdf_verify_check( 'README.txt "Stable tag"', $ilove_pdf_readme['stable'], ILOVE_PDF_VERSION );
$ilove_pdf_results[] = ilove_pdf_verify_check( 'ILOVE_PDF_API_CLIENT_VERSION', ILOVE_PDF_API_CLIENT_VERSION, $ilove_pdf_expected );

// 2. SDK patch applied and client version set (without the patch, getClientVersion() does not exist).
$ilove_pdf_results[] = ilove_pdf_verify_check( 'Ilovepdf::getClientVersion()', Ilovepdf::getClientVersion(), $ilove_pdf_expected );

// 3. SDK task request on the wire.
$ilove_pdf_results[] = ilove_pdf_verify_check( 'SDK task start request "v"', ilove_pdf_verify_sdk_start_request(), $ilove_pdf_expected );

// 4. Plugin requests to the user API. They require an administrator.
$ilove_pdf_admins = get_users(
    array(
        'role'   => 'administrator',
        'number' => 1,
        'fields' => 'ID',
    )
);

if ( empty( $ilove_pdf_admins ) ) {
    ilove_pdf_verify_out( 'No administrator user found to run the register/login/account checks.', true );
}

wp_set_current_user( (int) $ilove_pdf_admins[0] );

// phpcs:disable WordPress.Security.NonceVerification.Missing -- fake form data for the plugin handlers, no nonce field is sent.
$_POST = array(
    User_Auth::get_field_name()     => 'Verify Script',
    User_Auth::get_field_email()    => 'verify@example.com',
    User_Auth::get_field_password() => 'not-a-real-password',
);
// phpcs:enable

$ilove_pdf_auth = new User_Auth();

$ilove_pdf_request   = ilove_pdf_verify_capture_user_api_request( array( $ilove_pdf_auth, 'register_action' ) );
$ilove_pdf_results[] = ilove_pdf_verify_check( 'Register request "v" (POST body)', $ilove_pdf_request['args']['body']['v'] ?? null, $ilove_pdf_expected );

$ilove_pdf_request   = ilove_pdf_verify_capture_user_api_request( array( $ilove_pdf_auth, 'login_action' ) );
$ilove_pdf_results[] = ilove_pdf_verify_check( 'Login request "v" (POST body)', $ilove_pdf_request['args']['body']['v'] ?? null, $ilove_pdf_expected );

$_POST = array();

// Ignore the cached account data (without touching it) so get_user_data() hits the API.
add_filter( 'transient_' . User_Data::get_transient_key(), '__return_false' );

$ilove_pdf_request = ilove_pdf_verify_capture_user_api_request( array( User_Data::class, 'get_user_data' ) );
$ilove_pdf_query   = array();
if ( $ilove_pdf_request ) {
    wp_parse_str( (string) wp_parse_url( $ilove_pdf_request['url'], PHP_URL_QUERY ), $ilove_pdf_query );
}
$ilove_pdf_results[] = ilove_pdf_verify_check( 'Account data request "v" (query string)', $ilove_pdf_query['v'] ?? null, $ilove_pdf_expected );

remove_filter( 'transient_' . User_Data::get_transient_key(), '__return_false' );

ilove_pdf_verify_out( '' );

if ( in_array( false, $ilove_pdf_results, true ) ) {
    ilove_pdf_verify_out( 'FAILED: some requests do not carry the expected "v" parameter.', true );
}

ilove_pdf_verify_out( 'SUCCESS: all requests carry v=' . $ilove_pdf_expected );
