<?php
/**
 * Who is signed in, and the proof.
 *
 * @package Goya24
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tells the messenger who is signed in, in a way it can trust.
 *
 * The site already knows who is on the page. Without this the agent meets
 * every customer as a stranger and asks for an email the site has had all
 * along. When the workspace secret is present this server signs a short-lived
 * HS256 JWT (`data-user-token`) whose claims goya24 stores as verified
 * facts. The same secret still computes the legacy `hmac_sha256(secret, id)`
 * so older loaders keep working. The secret never leaves this server.
 *
 * Unsigned `data-user` is still sent when the site has no secret, so an
 * existing install that has not connected yet does not go silent.
 */
final class Goya24_Identity {

	/** Default JWT lifetime: one hour, matching Goya24's own issuer. */
	const DEFAULT_TTL = 3600;

	/** Longest JWT lifetime the backend will accept. */
	const MAX_TTL = 86400;

	/** Longest compact JWT the boot endpoint will read. */
	const MAX_TOKEN_CHARS = 4096;

	/**
	 * Legacy HMAC of the user id, kept for loaders that still send `user.hash`.
	 *
	 * @param string     $secret  The workspace's identity secret.
	 * @param string|int $user_id The user's id.
	 * @return string Lower-case hex.
	 */
	public static function sign( $secret, $user_id ) {
		return hash_hmac( 'sha256', (string) $user_id, (string) $secret );
	}

	/**
	 * A compact HS256 JWT for the signed-in user.
	 *
	 * Header is `{ "alg": "HS256", "typ": "JWT" }`. Payload always carries
	 * `sub`, `iat` and `exp`, plus any valid optional claims. Lifetime
	 * defaults to one hour and is capped at 24 hours.
	 *
	 * @param string               $secret The workspace's identity secret.
	 * @param array<string, mixed> $user   Identity fields: `id` or `sub`, and optional `name`, `email`, `phone`, `plan`, `attributes`.
	 * @param int                  $ttl    Lifetime in seconds.
	 * @param int                  $now    Unix time, for tests. Zero means now.
	 * @return string Compact JWT, or empty when the subject is missing.
	 */
	public static function issue_token( $secret, array $user, $ttl = self::DEFAULT_TTL, $now = 0 ) {
		$sub = self::subject( $user );
		if ( '' === $sub || '' === (string) $secret ) {
			return '';
		}

		$ttl = (int) $ttl;
		if ( $ttl < 1 ) {
			$ttl = self::DEFAULT_TTL;
		}
		if ( $ttl > self::MAX_TTL ) {
			$ttl = self::MAX_TTL;
		}

		$now = $now ? (int) $now : time();

		$payload = array(
			'sub' => $sub,
			'iat' => $now,
			'exp' => $now + $ttl,
		);

		$name = isset( $user['name'] ) ? self::clean_text( $user['name'], 200 ) : '';
		if ( '' !== $name ) {
			$payload['name'] = $name;
		}

		$email = isset( $user['email'] ) ? self::clean_text( $user['email'], 320 ) : '';
		if ( '' !== $email ) {
			$payload['email'] = $email;
		}

		$phone = isset( $user['phone'] ) ? self::clean_text( $user['phone'], 64 ) : '';
		if ( '' !== $phone ) {
			$payload['phone'] = $phone;
		}

		$plan = isset( $user['plan'] ) ? self::clean_text( $user['plan'], 120 ) : '';
		if ( '' !== $plan ) {
			$payload['plan'] = $plan;
		}

		if ( isset( $user['attributes'] ) ) {
			$attributes = self::clean_attributes( $user['attributes'] );
			if ( $attributes ) {
				$payload['attributes'] = $attributes;
			}
		}

		$token = self::encode_token( (string) $secret, $payload );
		if ( strlen( $token ) > self::MAX_TOKEN_CHARS && isset( $payload['attributes'] ) ) {
			unset( $payload['attributes'] );
			$token = self::encode_token( (string) $secret, $payload );
		}

		return strlen( $token ) > self::MAX_TOKEN_CHARS ? '' : $token;
	}

	/**
	 * The signed-in user as the messenger tag wants it.
	 *
	 * Signed when the site has the secret; sent as a claim (which goya24
	 * marks as one) when it does not. Null for a visitor, or when the site
	 * chose not to identify anybody.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current() {
		if ( ! Goya24_Options::get( 'identify' ) || ! is_user_logged_in() ) {
			return null;
		}

		$user = wp_get_current_user();
		if ( ! $user->ID ) {
			return null;
		}

		$data = array(
			'id'    => (string) $user->ID,
			'email' => (string) $user->user_email,
			'name'  => (string) $user->display_name,
		);

		/**
		 * What the messenger is told about the signed-in user.
		 *
		 * Return null to keep this visitor anonymous. `id`, `email`, `name`,
		 * `phone`, `plan` and `attributes` are the fields the messenger
		 * reads; the id is signed after this filter runs, so a changed id
		 * is still proven. `attributes` is a flat map of scalar traits.
		 *
		 * @param array<string, mixed>|null $data The user as the tag will carry it.
		 * @param WP_User                   $user The signed-in user.
		 */
		$data = apply_filters( 'goya24_user', $data, $user );
		if ( ! is_array( $data ) || empty( $data['id'] ) ) {
			return null;
		}

		$out = array();
		foreach ( array( 'id', 'email', 'name', 'plan', 'phone' ) as $field ) {
			if ( isset( $data[ $field ] ) && '' !== (string) $data[ $field ] ) {
				$out[ $field ] = (string) $data[ $field ];
			}
		}

		if ( isset( $data['attributes'] ) ) {
			$attributes = self::clean_attributes( $data['attributes'] );
			if ( $attributes ) {
				$out['attributes'] = $attributes;
			}
		}

		$secret = Goya24_Options::secret();
		if ( '' !== $secret ) {
			$out['hash'] = self::sign( $secret, $out['id'] );
		}

		return $out;
	}

	/**
	 * The JWT subject: `sub` if present, otherwise `id`. Bools are refused.
	 *
	 * @param array<string, mixed> $user Identity fields.
	 * @return string Empty when the subject cannot be used.
	 */
	private static function subject( array $user ) {
		$raw = null;
		if ( array_key_exists( 'sub', $user ) ) {
			$raw = $user['sub'];
		} elseif ( array_key_exists( 'id', $user ) ) {
			$raw = $user['id'];
		}

		if ( is_bool( $raw ) || ( ! is_string( $raw ) && ! is_int( $raw ) ) ) {
			return '';
		}

		$sub = trim( (string) $raw );
		if ( '' === $sub ) {
			return '';
		}

		return self::clip( $sub, 200 );
	}

	/**
	 * Compact JWT: base64url(header).base64url(payload).base64url(signature).
	 *
	 * @param string               $secret  Signing key, raw UTF-8.
	 * @param array<string, mixed> $payload Claims.
	 * @return string Empty when JSON encoding fails.
	 */
	private static function encode_token( $secret, array $payload ) {
		$header = array(
			'alg' => 'HS256',
			'typ' => 'JWT',
		);

		$header_json  = wp_json_encode( $header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$payload_json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $header_json ) || ! is_string( $payload_json ) ) {
			return '';
		}

		$signing_input = self::base64url( $header_json ) . '.' . self::base64url( $payload_json );
		$signature     = hash_hmac( 'sha256', $signing_input, $secret, true );

		return $signing_input . '.' . self::base64url( $signature );
	}

	/**
	 * URL-safe Base64 without padding, as JWT requires.
	 *
	 * @param string $data Raw bytes.
	 * @return string
	 */
	private static function base64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT transport encoding, not obfuscation.
	}

	/**
	 * A claim the backend will store: strings only, control characters gone.
	 *
	 * @param mixed $value Candidate.
	 * @param int   $max   Longest the backend keeps.
	 * @return string Empty when the value is not a usable string.
	 */
	private static function clean_text( $value, $max ) {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$text     = trim( $value );
		$stripped = preg_replace( '/[\x00-\x1F\x7F]/', '', $text );
		$text     = is_string( $stripped ) ? trim( $stripped ) : '';
		if ( '' === $text ) {
			return '';
		}

		return self::clip( $text, $max );
	}

	/**
	 * Flat scalar traits the JWT may carry.
	 *
	 * @param mixed $attributes Candidate map.
	 * @return array<string, bool|int|float|string>
	 */
	private static function clean_attributes( $attributes ) {
		if ( ! is_array( $attributes ) ) {
			return array();
		}

		$clean = array();
		foreach ( $attributes as $key => $value ) {
			if ( count( $clean ) >= 50 ) {
				break;
			}
			$key = trim( (string) $key );
			if ( '' === $key || self::length( $key ) > 64 ) {
				continue;
			}

			$kept = self::clean_attribute_value( $value );
			if ( null !== $kept ) {
				$clean[ $key ] = $kept;
			}
		}

		return $clean;
	}

	/**
	 * One attribute value: a scalar, or null when the backend would skip it.
	 *
	 * @param mixed $value Candidate.
	 * @return bool|int|float|string|null
	 */
	private static function clean_attribute_value( $value ) {
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}

		$text     = trim( $value );
		$stripped = preg_replace( '/[\x00-\x1F\x7F]/', '', $text );
		$text     = is_string( $stripped ) ? trim( $stripped ) : '';

		return self::clip( $text, 1000 );
	}

	/**
	 * Truncate to a character count.
	 *
	 * @param string $text What to clip.
	 * @param int    $max  Longest kept.
	 * @return string
	 */
	private static function clip( $text, $max ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max );
		}
		return substr( $text, 0, $max );
	}

	/**
	 * Character length.
	 *
	 * @param string $text What to measure.
	 * @return int
	 */
	private static function length( $text ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text );
		}
		return strlen( $text );
	}
}
