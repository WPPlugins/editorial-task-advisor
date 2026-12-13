<?php
namespace MARR\Rebuild\Writing;

defined( 'ABSPATH' ) || exit;

/** Render and send the same fixed request, bound to the current credential revision. */
final class FreeProviderBoundary {
	public static function describe( string $provider, string $mode, string $title, string $text, int $source = 0 ): ?array {
		return self::review( $provider, $mode, $title, $text, $source, ProviderKeyVault::binding( $provider ) );
	}

	public static function review( string $provider, string $mode, string $title, string $text, int $source, ?string $credential ): ?array {
		try {
			$request = ProviderRequests::prepare( $provider, $mode, $title, $text, $source );
			if ( null === $request ) {
				return null;
			}
			$headers = array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' );
			switch ( $provider ) {
				case 'openai':
					$headers['Authorization'] = 'Bearer [API key]';
					break;
				case 'gemini':
					$headers['x-goog-api-key'] = '[API key]';
					break;
				case 'claude':
					$headers['x-api-key'] = '[API key]';
					$headers['anthropic-version'] = '2023-06-01';
					break;
			}
			$user_agent = 'Editorial Task Advisor/' . MARR_VERSION;
			$binding = hash( 'sha256', json_encode( array( $request, $headers, $user_agent, $credential ), JSON_THROW_ON_ERROR ) );
			return array(
				'state' => 'not_sent', 'key_ready' => null !== $credential, 'recipient' => $request['url'],
				'model' => $request['model'], 'headers' => $headers, 'user_agent' => $user_agent,
				'body' => $request['body'], 'selection_sha256' => $binding,
			);
		} catch ( \JsonException $e ) {
			return null;
		}
	}

	/** Called after the administrator's matching one-use confirmation has been consumed. */
	public static function send( string $provider, string $mode, string $title, string $text, int $source, string $expected ): ?string {
		try {
			return ProviderKeyVault::send_reviewed( $provider, $mode, $title, $text, $source, $expected );
		} catch ( \Throwable $e ) {
			// Transport and upstream exceptions can contain request data or provider credentials.
			return null;
		}
	}
}
