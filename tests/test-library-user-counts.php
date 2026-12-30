<?php
/**
 * Tests the Users column and "No user accounts" filter on /adminlib and /adminlib-ls: renders both pages with
 * WordPress stubs and an in-memory SQLite database standing in for the ILL and WordPress tables.
 *
 *   php tests/test-library-user-counts.php      (needs the sqlite3 extension)
 */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 403 ); exit; }
define( 'ABSPATH', __DIR__ . '/' );

class WP_User { public int $ID = 1; public array $roles = [ 'illadmin' ]; }
class Rows {
    public int $num_rows; public function __construct( public array $rows ) { $this->num_rows = count( $rows ); }
    public function fetch_assoc() { return array_shift( $this->rows ); }
}
class Fake_DB {
    public SQLite3 $s;
    public function __construct() { $this->s = new SQLite3( ':memory:' ); $this->s->enableExceptions( true ); }
    public function query( string $sql ) { $q = $this->s->query( $sql ); $o = []; while ( $r = $q->fetchArray( SQLITE3_ASSOC ) ) { $o[] = $r; } return new Rows( $o ); }
    public function real_escape_string( string $v ): string { return SQLite3::escapeString( $v ); }
}
class SEAL_DB {
    public static string $sealLIB = 'lib'; public static Fake_DB $db;
    public static function get() { return self::$db; }
    public static function esc( string $v ): string { return self::$db->real_escape_string( $v ); }
}
class Fake_WPDB {
    public string $usermeta = 'usermeta'; public string $users = 'users';
    public function get_results( string $sql ): array { return array_map( fn( $r ) => (object) $r, SEAL_DB::$db->query( $sql )->rows ); }
}
class SEAL_Org_Rules { public static function systems(): array { return [ 'AA' => 'System A', 'BB' => 'System B' ]; } }
function wp_get_current_user() { return new WP_User(); }
function get_user_meta( $id, $k, $one = false ) { return $k === 'home_system' ? 'AA' : ''; }
function seal_config( $k ) { return $k === 'system_name' ? 'Town ILL' : ''; }
function home_url( $p = '' ) { return 'https://example.org' . $p; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return str_replace( '&', '&#038;', (string) $s ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function wp_unslash( $s ) { return $s; }
function checked( $a, $b = true ) { if ( (string) $a === (string) $b ) { echo " checked='checked'"; } }
function selected( $a, $b = true ) { if ( (string) $a === (string) $b ) { echo " selected='selected'"; } }
function add_query_arg( $a, $b, $c = null ) { return is_array( $a ) ? $b . '?' . http_build_query( $a ) : "$c?$a=$b"; }

$inc = dirname( __DIR__ ) . '/includes/';
require $inc . 'class-seal-functions.php';
require $inc . 'pages/class-seal-page-base.php';
require $inc . 'pages/class-seal-page-adminlib.php';
require $inc . 'pages/class-seal-page-adminlib-ls.php';

SEAL_DB::$db = new Fake_DB(); $GLOBALS['wpdb'] = new Fake_WPDB();
$s = SEAL_DB::$db->s;
$s->exec( "CREATE TABLE lib (recnum INTEGER, Name TEXT, alias TEXT, participant INTEGER, suspend INTEGER, system TEXT, oclc TEXT, loc TEXT, ill_email TEXT);
CREATE TABLE users (ID INTEGER); CREATE TABLE usermeta (user_id INTEGER, meta_key TEXT, meta_value TEXT);
INSERT INTO lib VALUES (1,'Twousers','a',1,0,'AA','','NTWO','x'),(2,'Managed','b',1,0,'AA','','nmgd','x'),(3,'Empty','c',1,0,'AA','','NEMP','x'),
 (4,'Noloc','d',0,0,'AA','',NULL,'x'),(5,'Elsewhere','e',0,0,'BB','','NELS','x'),(6,'Quote','f',1,0,'AA','','O''Q','x');
INSERT INTO users VALUES (1),(2),(3);
INSERT INTO usermeta VALUES (1,'address_loc_code','NTWO'),(2,'address_loc_code',' ntwo '),(3,'address_loc_code','O''Q'),
 (1,'seal_extra_locs','NTWO, nmgd,NMGD'),(99,'address_loc_code','NEMP'),(3,'seal_extra_locs','')" );

$fail = 0;
function t( string $name, bool $ok, string $extra = '' ): void { global $fail; if ( ! $ok ) { $fail++; } echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : "  $extra" ) . "\n"; }
/** Render a page; returns [ library name => text of its Users cell ] and leaves the HTML in $html. */
function page( string $class, array $post ): array {
    global $html;
    $_POST = $_REQUEST = $post; $_GET = []; $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    ob_start(); ( new $class() )->render(); $html = ob_get_clean();
    preg_match_all( '#<tr>\s*(<td.*?)</tr>#s', $html, $m );
    $out = [];
    foreach ( $m[1] as $row ) {
        preg_match_all( '#<td[^>]*>(.*?)</td>#s', $row, $c );
        if ( count( $c[1] ) === 8 ) { $out[ trim( $c[1][0] ) ] = trim( strip_tags( $c[1][6] ) ); }
    }
    ksort( $out );
    return $out;
}

$c = SEAL_Functions::loc_user_counts();
t( 'counts: case and spaces ignored; own library is not also "managing"; deleted accounts ignored',
    $c == [ 'NTWO' => [ 'users' => 2, 'managing' => 0 ], "O'Q" => [ 'users' => 1, 'managing' => 0 ], 'NMGD' => [ 'users' => 0, 'managing' => 1 ] ], json_encode( $c ) );
t( 'no accounts at all: the filter matches every library', SEAL_Functions::no_users_sql( [] ) === '1=1' );

foreach ( [ 'SEAL_Page_adminlib' => [ 'Elsewhere' ], 'SEAL_Page_adminlib_ls' => [] ] as $class => $more ) {
    $all = page( $class, [] );
    t( "$class: column", str_starts_with( $all['Twousers'] ?? '', '2' ) && ( $all['Managed'] ?? '' ) === '0 (+1 managing)' && ( $all['Empty'] ?? '' ) === '0' && str_starts_with( $all['Noloc'] ?? '', '–' ), json_encode( $all ) );
    t( "$class: count links to the accounts", (bool) preg_match( '#adminlib-accounts(-ls\?search|\?filter_loc)=NTWO"#', $html ) );
    $want = array_merge( [ 'Empty', 'Noloc' ], $more ); sort( $want );
    $got  = array_keys( page( $class, [ 'firstpass' => 'no', 'filter_nousers' => 'yes' ] ) );
    t( "$class: No user accounts filter", $got === $want, json_encode( $got ) );
    $got = array_keys( page( $class, [ 'firstpass' => 'no', 'filter_nousers' => 'yes', 'filter_illpart' => 'yes' ] ) );
    t( "$class: combined with ILL participant", $got === [ 'Empty' ], json_encode( $got ) );
}
page( 'SEAL_Page_adminlib', [ 'filter_nousers' => 'yes', 'filter_numresults' => '1' ] );
t( 'paging keeps the filter', str_contains( $html, "<input type='hidden' name='filter_nousers' value='yes'>" ) );

echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n";
exit( $fail ? 1 : 0 );
