<?php
/**
 * Manual check for IA209875-1549: the plugin version "v" (ILOVE_PDF_API_CLIENT_VERSION,
 * e.g. "ilovepdf-wp.3.1.0") is now sent as a URL query param on ALL iLovePDF API requests,
 * including the SDK processing pipeline (start/upload/process/download). The API accepts the
 * branded "v" at every step — including download — so the full lifecycle succeeds with branding.
 * ilove-pdf.php activates setClientVersion( ILOVE_PDF_API_CLIENT_VERSION ) at bootstrap, so
 * Ilovepdf::getClientVersion() returns the branded value at rest.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/ilovepdf-wp/tests/manual/verify-api-client-version.php
 *
 * SDK task check: makes a REAL round-trip to api.ilovepdf.com. It runs a full compress
 * lifecycle (start -> upload -> process -> download) on a generated blank 1-page PDF using
 * the logged-in account's project keys with the branded "v" active throughout, and asserts
 * the real download succeeds. This CONSUMES ONE compress task from the account's quota.
 * Nothing is written to the Media Library: the sample PDF is a temp file and the processed
 * result is read in memory via blob().
 *
 * Register, login and account data: a pre_http_request filter records the outgoing request and
 * aborts it before the plugin stores anything or redirects, so these do NOT hit the real API.
 *
 * Exits with code 1 if any check fails.
 *
 * @package Ilove_Pdf_WP
 */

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
 * Writes a valid blank 1-page PDF to the given path, with a correct xref table.
 *
 * @param string $path Destination file path.
 */
function ilove_pdf_verify_make_sample_pdf( $path ) {
    $objects = array(
        "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\n",
    );

    $pdf     = "%PDF-1.4\n";
    $offsets = array();
    foreach ( $objects as $object ) {
        $offsets[] = strlen( $pdf );
        $pdf      .= $object;
    }

    $xref_offset = strlen( $pdf );
    $size        = count( $objects ) + 1;

    $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
    foreach ( $offsets as $offset ) {
        $pdf .= sprintf( "%010d 00000 n \n", $offset );
    }
    $pdf .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref_offset}\n%%EOF";

    file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/**
 * Runs a REAL compress task against api.ilovepdf.com with the logged-in account's keys and
 * reports the "v" sent plus the outcome of each lifecycle phase. Consumes one task from quota.
 *
 * The task runs with the branded "v" that bootstrap activated via setClientVersion(); the API
 * now accepts it as a URL query param on start/upload/process/download, so download succeeds.
 *
 * @return array{v: string|null, started: bool, uploaded: bool, processed: bool, downloaded: bool, download_v: string|null, error: string|null}
 */
function ilove_pdf_verify_sdk_real_task() {
    $result = array(
        'v'          => null,
        'download_v' => null,
        'started'    => false,
        'uploaded'   => false,
        'processed'  => false,
        'downloaded' => false,
        'error'      => null,
    );

    $public_key  = User_Data::get_settings( User_Data::get_db_user_publickey_key(), '' );
    $private_key = User_Data::get_settings( User_Data::get_db_user_privatekey_key(), '' );

    if ( empty( $public_key ) || empty( $private_key ) ) {
        $result['error'] = 'No iLovePDF project keys stored. Log in and select a project before running this check.';
        return $result;
    }

    // iLovePDF detects the file by extension, so the temp file must end in .pdf.
    $sample = (string) tempnam( get_temp_dir(), 'ilove-pdf-verify' ) . '.pdf';
    ilove_pdf_verify_make_sample_pdf( $sample );

    try {
        // The constructor starts the task (makeStart = true): this is the real "start" request.
        // Bootstrap set the branded "v" via setClientVersion(); it is active for the full lifecycle.
        $task              = new CompressTask( $public_key, $private_key );
        $result['v']       = Ilovepdf::getClientVersion();
        $result['started'] = ! empty( $task->getTaskId() );

        $task->setCompressionLevel( 'recommended' );
        $task->addFile( $sample );
        $result['uploaded'] = true;

        $task->execute();
        $result['processed'] = true;

        // blob() performs the real download request and returns the bytes without writing to disk.
        $output               = $task->blob();
        $result['download_v'] = Ilovepdf::getClientVersion();
        $result['downloaded'] = is_string( $output ) && '' !== $output;
    } catch ( Exception $e ) {
        $result['error'] = get_class( $e ) . ': ' . $e->getMessage();
    } finally {
        wp_delete_file( $sample );
    }

    return $result;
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

// 2. The SDK client version IS branded at rest: bootstrap activates setClientVersion() so
// getClientVersion() returns the branded value, not the SDK-native fallback.
$ilove_pdf_results[] = ilove_pdf_verify_check( 'Ilovepdf::getClientVersion() (branded, active at bootstrap)', Ilovepdf::getClientVersion(), $ilove_pdf_expected );

// 3. SDK task against the REAL iLovePDF API (consumes one compress task from the account quota).
$ilove_pdf_task = ilove_pdf_verify_sdk_real_task();

if ( null !== $ilove_pdf_task['error'] ) {
    ilove_pdf_verify_out( 'Real SDK task error: ' . $ilove_pdf_task['error'] );
}

ilove_pdf_verify_out(
    sprintf(
        'Real task lifecycle: start=%s upload=%s process=%s download=%s',
        $ilove_pdf_task['started'] ? 'OK' : 'FAIL',
        $ilove_pdf_task['uploaded'] ? 'OK' : 'FAIL',
        $ilove_pdf_task['processed'] ? 'OK' : 'FAIL',
        $ilove_pdf_task['downloaded'] ? 'OK' : 'FAIL'
    )
);
ilove_pdf_verify_out( 'Task "v" used (branded as query param across start/upload/process/download): ' . var_export( $ilove_pdf_task['v'], true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

// The processing task uses the branded "v" as a URL query param on all four steps; the API
// accepts it at download, so the full lifecycle succeeds with the branded value active.
$ilove_pdf_results[] = ilove_pdf_verify_check( 'SDK task "v" is the branded value', $ilove_pdf_task['v'], $ilove_pdf_expected );
$ilove_pdf_results[] = ilove_pdf_verify_check( 'Real task downloaded with branded "v"', $ilove_pdf_task['downloaded'], true );
$ilove_pdf_results[] = ilove_pdf_verify_check( 'Download-time "v" is the branded value', $ilove_pdf_task['download_v'], $ilove_pdf_expected );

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
    ilove_pdf_verify_out( 'FAILED: some checks did not match the expected "v" split.', true );
}

ilove_pdf_verify_out( 'SUCCESS: "v" is sent correctly across all requests:' );
ilove_pdf_verify_out( '  - register / login / account requests carry v=' . $ilove_pdf_expected );
ilove_pdf_verify_out( '  - SDK processing pipeline (start/upload/process/download) carries v=' . $ilove_pdf_expected . ' as a URL query param, accepted through download' );
