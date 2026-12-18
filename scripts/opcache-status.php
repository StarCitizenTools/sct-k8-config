<?php
// Prints php-fpm's opcache usage. The php CLI has its own, empty cache, so
// this sends one FastCGI request to the pod's php-fpm and has it report.
$script = '/tmp/opcache-status-' . bin2hex( random_bytes( 4 ) ) . '.php';
file_put_contents( $script, '<?php echo json_encode( [ "sapi" => PHP_SAPI, ' .
	'"status" => opcache_get_status( false ), ' .
	'"directives" => opcache_get_configuration()["directives"] ] );' );
chmod( $script, 0644 );

$params = [
	'SCRIPT_FILENAME' => $script,
	'SCRIPT_NAME' => '/opcache-status.php',
	'REQUEST_URI' => '/opcache-status.php',
	'REQUEST_METHOD' => 'GET',
	'QUERY_STRING' => '',
	'GATEWAY_INTERFACE' => 'CGI/1.1',
	'SERVER_PROTOCOL' => 'HTTP/1.1',
	'REMOTE_ADDR' => '127.0.0.1',
	'SERVER_NAME' => 'localhost',
	'SERVER_PORT' => '80',
];
$len = static fn ( $l ) => $l < 128 ? chr( $l ) : pack( 'N', $l | 0x80000000 );
$record = static fn ( $type, $content ) => pack( 'CCnnCC', 1, $type, 1, strlen( $content ), 0, 0 ) . $content;
$body = '';
foreach ( $params as $k => $v ) {
	$body .= $len( strlen( $k ) ) . $len( strlen( $v ) ) . $k . $v;
}

$sock = stream_socket_client( 'tcp://127.0.0.1:9000', $errno, $errstr, 5 );
if ( !$sock ) {
	unlink( $script );
	fwrite( STDERR, "Could not reach php-fpm: $errstr\n" );
	exit( 1 );
}
// BEGIN_REQUEST (responder role), PARAMS, empty PARAMS, empty STDIN
fwrite( $sock, $record( 1, pack( 'nCx5', 1, 0 ) ) . $record( 4, $body ) . $record( 4, '' ) . $record( 5, '' ) );
$out = '';
while ( ( $header = fread( $sock, 8 ) ) !== false && strlen( $header ) === 8 ) {
	$r = unpack( 'Cver/Ctype/nid/nlen/Cpad/Cres', $header );
	$content = $r['len'] ? stream_get_contents( $sock, $r['len'] ) : '';
	if ( $r['pad'] ) {
		fread( $sock, $r['pad'] );
	}
	if ( $r['type'] === 6 ) {
		$out .= $content;
	} elseif ( $r['type'] === 7 ) {
		fwrite( STDERR, $content );
	} elseif ( $r['type'] === 3 ) {
		break;
	}
}
unlink( $script );

$data = json_decode( substr( $out, strpos( $out, "\r\n\r\n" ) + 4 ), true );
if ( !is_array( $data ) || $data['sapi'] !== 'fpm-fcgi' || !is_array( $data['status'] ) ) {
	fwrite( STDERR, "Unexpected response from php-fpm:\n$out\n" );
	exit( 1 );
}
$s = $data['status'];
$d = $data['directives'];
$m = $s['memory_usage'];
$i = $s['interned_strings_usage'];
$st = $s['opcache_statistics'];
$mib = static fn ( $b ) => sprintf( '%.1f MiB', $b / 1048576 );
printf( "cache full:        %s\n", $s['cache_full'] ? 'YES' : 'no' );
printf( "restart pending:   %s\n", $s['restart_pending'] ? 'yes' : 'no' );
printf( "uptime:            %.1f h\n", ( time() - $st['start_time'] ) / 3600 );
// used_memory includes the interned strings buffer, which is reported below
printf( "scripts memory:    %s used, %s free, %s wasted (of %s total)\n",
	$mib( $m['used_memory'] - $i['buffer_size'] ), $mib( $m['free_memory'] ),
	$mib( $m['wasted_memory'] ), $mib( $d['opcache.memory_consumption'] ) );
printf( "interned strings:  %s used, %s free (of %s), %d strings\n",
	$mib( $i['used_memory'] ), $mib( $i['free_memory'] ), $mib( $i['buffer_size'] ),
	$i['number_of_strings'] );
printf( "scripts:           %d cached, %d keys, %d key slots (max_accelerated_files %d)\n",
	$st['num_cached_scripts'], $st['num_cached_keys'], $st['max_cached_keys'],
	$d['opcache.max_accelerated_files'] );
printf( "hit rate:          %.2f%% (%d hits, %d misses)\n",
	$st['opcache_hit_rate'], $st['hits'], $st['misses'] );
printf( "restarts:          %d out of memory, %d hash full, %d manual\n",
	$st['oom_restarts'], $st['hash_restarts'], $st['manual_restarts'] );
