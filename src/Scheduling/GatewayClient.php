<?php

namespace MediaWiki\Extension\TranslationQA\Scheduling;

use stdClass;
use Wikimedia\AtEase\AtEase;

/** One socket per operation. The peer must close its write end to finish the reply. */
final readonly class GatewayClient {
	private const LIMIT = 4194304;

	public function __construct( private string $socket = '/run/translationqa/gateway.sock' ) {
	}

	public function exchange( array $operation ): ?stdClass {
		$json = json_encode( $operation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		if ( strlen( $json ) > self::LIMIT ) {
			return (object)[ 'state' => 'not-sent' ];
		}
		return AtEase::quietCall( $this->send( ... ), $json );
	}

	private function send( string $json ): ?stdClass {
		$stream = stream_socket_client( 'unix://' . $this->socket, timeout: 3 );
		if ( !$stream ) {
			// Once connected, any missing acknowledgement is ambiguous.
			return (object)[ 'state' => 'not-sent' ];
		}
		try {
			stream_set_timeout( $stream, 95 );
			while ( $json !== '' ) {
				$sent = fwrite( $stream, $json );
				if ( !$sent ) {
					return null;
				}
				$json = substr( $json, $sent );
			}
			if ( !stream_socket_shutdown( $stream, STREAM_SHUT_WR ) ) {
				return null;
			}
			$raw = stream_get_contents( $stream, self::LIMIT + 1 );
			if ( !$raw || strlen( $raw ) > self::LIMIT || !feof( $stream ) ) {
				return null;
			}
			$reply = json_decode( $raw, false, 16 );
			return $reply instanceof stdClass ? $reply : null;
		} finally {
			fclose( $stream );
		}
	}
}
