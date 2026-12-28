<?php
/**
 * OutboundUrlGuard.
 * php version 5.6
 *
 * @category OutboundUrlGuard
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    x.x.x
 */

namespace SureTriggers\Support;

use WP_Error;

/**
 * Stops OttoKit actions from fetching internal or cloud-metadata addresses.
 *
 * Actions that fetch a URL from an automation (images, attachments, "send
 * data" endpoints, media sideloads) use wp_safe_remote_*() / download_url(),
 * which run WordPress's wp_http_validate_url(). That check misses link-local
 * (169.254.0.0/16, used by cloud metadata services), carrier-grade NAT
 * (100.64.0.0/10) and IPv6, and the resolved address can change between the
 * check and the connection (DNS rebinding).
 *
 * While an action runs, every request that already asked to be safe
 * (`reject_unsafe_urls`) is checked here on its first hop and on every
 * redirect: all A/AAAA records must be public addresses. With the cURL
 * transport the connection is pinned to the address that was checked
 * (without cURL, or through a WP_PROXY_* proxy, the checks still run but
 * the connection is not pinned). Requests that did not ask to be safe, and
 * requests outside an action, are left alone.
 *
 * Hosts a site already allows with core's `http_request_host_is_external`
 * filter (for wp_safe_remote_*()) stay allowed, except cloud metadata
 * addresses.
 *
 * @category OutboundUrlGuard
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    x.x.x
 */
class OutboundUrlGuard {

	/**
	 * Request-args flag that marks a guarded request.
	 */
	const ARG = 'st_outbound_guard';

	/**
	 * Nesting depth of enable() calls.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Hop currently in flight: url plus the address it was checked against.
	 *
	 * @var array{url: string, host: string, port: int, ip: string}|null
	 */
	private static $current = null;

	/**
	 * Why the last URL check failed: invalid, unresolved or blocked.
	 *
	 * @var string
	 */
	private static $last_error = '';

	/**
	 * Non-public IPv4 ranges (RFC 6890 special-purpose and similar).
	 *
	 * @var string[]
	 */
	private static $blocked_ipv4 = [
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'168.63.129.16/32',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	];

	/**
	 * Non-public IPv6 ranges.
	 *
	 * @var string[]
	 */
	private static $blocked_ipv6 = [
		'::/128',
		'::1/128',
		'100::/64',
		'2001::/32',
		'2001:db8::/32',
		'64:ff9b:1::/48',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	];

	/**
	 * Cloud metadata endpoints: never allowed, whatever filters say.
	 *
	 * @var string[]
	 */
	private static $metadata_ranges = [
		'169.254.0.0/16',
		'168.63.129.16/32',
		'100.100.100.200/32',
		'fd00:ec2::254/128',
	];

	/**
	 * Start guarding safe requests (call before running an action).
	 *
	 * @return void
	 */
	public static function enable() {
		if ( 0 === self::$depth++ ) {
			add_filter( 'http_request_args', [ __CLASS__, 'mark_request' ], PHP_INT_MAX, 2 ); // phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args -- Only flags the request, does not change the timeout.
			add_filter( 'pre_http_request', [ __CLASS__, 'check_first_hop' ], PHP_INT_MAX, 3 );
			add_action( 'http_api_curl', [ __CLASS__, 'pin_connection' ], 10, 3 );
			add_action( 'requests-requests.before_redirect', [ __CLASS__, 'check_redirect' ], 10, 1 );
			add_action( 'http_api_debug', [ __CLASS__, 'request_finished' ], 10, 0 );
		}
	}

	/**
	 * Stop guarding (call after the action, also on failure).
	 *
	 * @return void
	 */
	public static function disable() {
		if ( self::$depth > 0 && 0 === --self::$depth ) {
			remove_filter( 'http_request_args', [ __CLASS__, 'mark_request' ], PHP_INT_MAX );
			remove_filter( 'pre_http_request', [ __CLASS__, 'check_first_hop' ], PHP_INT_MAX );
			remove_action( 'http_api_curl', [ __CLASS__, 'pin_connection' ], 10 );
			remove_action( 'requests-requests.before_redirect', [ __CLASS__, 'check_redirect' ], 10 );
			remove_action( 'http_api_debug', [ __CLASS__, 'request_finished' ], 10 );
			self::$current = null;
		}
	}

	/**
	 * Mark requests that asked to be safe.
	 *
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return array
	 */
	public static function mark_request( $args, $url ) {
		if ( is_array( $args ) && ! empty( $args['reject_unsafe_urls'] ) ) {
			$args[ self::ARG ] = true;
		}
		return $args;
	}

	/**
	 * Check the first hop of a guarded request before it is sent.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array                $args Request args.
	 * @param string               $url  URL.
	 * @return false|array|WP_Error
	 */
	public static function check_first_hop( $pre, $args, $url ) {
		self::$current = null;

		if ( false !== $pre || empty( $args[ self::ARG ] ) ) {
			return $pre;
		}

		$hop = self::check_url( (string) $url );
		if ( null === $hop ) {
			return self::blocked_error();
		}

		self::$current = $hop;
		return $pre;
	}

	/**
	 * Check a redirect target of the guarded request in flight.
	 *
	 * @param string $location Absolute redirect URL.
	 * @return void
	 *
	 * @throws \Exception When the target is not a public address (turned into a WP_Error by WP_Http).
	 */
	public static function check_redirect( $location ) {
		if ( null === self::$current ) {
			return;
		}

		$hop = self::check_url( (string) $location );
		if ( null === $hop ) {
			self::$current   = null;
			$message         = self::blocked_error()->get_error_message();
			$exception_class = class_exists( '\WpOrg\Requests\Exception' ) ? '\WpOrg\Requests\Exception' : '\Requests_Exception';
			throw new $exception_class( $message, 'wp_http.redirect_failed_validation' ); // @phpstan-ignore-line -- Requests_Exception on WordPress < 6.2.
		}

		self::$current = $hop;
	}

	/**
	 * Pin the cURL connection of a guarded hop to the address that was checked.
	 *
	 * @param \CurlHandle $handle cURL handle.
	 * @param array       $args   Request args.
	 * @param string      $url    URL.
	 * @return void
	 */
	public static function pin_connection( $handle, $args, $url ) {
		if ( empty( $args[ self::ARG ] ) || null === self::$current || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return;
		}

		$ip = self::$current['ip'];
		if ( false !== strpos( $ip, ':' ) ) {
			$ip = '[' . $ip . ']';
		}

		curl_setopt( $handle, CURLOPT_RESOLVE, [ self::$current['host'] . ':' . self::$current['port'] . ':' . $ip ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
	}

	/**
	 * Forget the hop once WordPress has finished the request.
	 *
	 * @return void
	 */
	public static function request_finished() {
		self::$current = null;
	}

	/**
	 * Error for the last failed check, with a code that says why.
	 *
	 * @return WP_Error
	 */
	private static function blocked_error() {
		switch ( self::$last_error ) {
			case 'unresolved':
				return new WP_Error( 'st_outbound_unresolved', __( 'The URL\'s host name could not be resolved.', 'suretriggers' ) );
			case 'blocked':
				return new WP_Error( 'st_outbound_blocked', __( 'Requests to internal or private network addresses are not allowed.', 'suretriggers' ) );
			default:
				return new WP_Error( 'st_outbound_invalid_url', __( 'A valid URL was not provided.', 'suretriggers' ) );
		}
	}

	/**
	 * Whether a URL is http(s) and every address its host resolves to is public.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_public_url( $url ) {
		return null !== self::check_url( $url );
	}

	/**
	 * Whether an IP address is a public (globally routable) address.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		$ip = trim( (string) $ip, '[] ' );

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$is_ipv6 = false !== strpos( $ip, ':' );

		if ( $is_ipv6 ) {
			// IPv6 forms that carry an IPv4 address: check the embedded one.
			$embedded = self::embedded_ipv4( $ip );
			if ( null !== $embedded ) {
				return self::is_public_ip( $embedded );
			}
		}

		foreach ( $is_ipv6 ? self::$blocked_ipv6 : self::$blocked_ipv4 as $cidr ) {
			if ( self::ip_in_cidr( $ip, $cidr ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Validate a URL and pick the address to connect to.
	 *
	 * @param string $url URL.
	 * @return array{url: string, host: string, port: int, ip: string}|null Null when not allowed.
	 */
	private static function check_url( $url ) {
		self::$last_error = 'invalid';

		// Characters that HTTP clients and URL parsers disagree on.
		if ( ! is_string( $url ) || preg_match( '/[\\\\\x00-\x20\x7f]/', $url ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}

		// More than one "@" in the authority is parsed differently by
		// different clients.
		$authority = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $url );
		$authority = (string) strtok( $authority, '/?#' );
		if ( substr_count( $authority, '@' ) > 1 ) {
			return null;
		}

		$host = self::to_ascii_host( strtolower( trim( $parts['host'], '[]' ) ) );
		if ( null === $host || '' === $host || 'localhost' === $host || '.localhost' === substr( $host, -10 ) ) {
			return null;
		}

		$ips = self::resolve_host( $host );
		if ( empty( $ips ) ) {
			self::$last_error = 'unresolved';
			return null;
		}

		$allowed_by_site = null;
		foreach ( $ips as $ip ) {
			if ( self::is_public_ip( $ip ) ) {
				continue;
			}
			if ( self::is_metadata_ip( $ip ) ) {
				self::$last_error = 'blocked';
				return null;
			}
			if ( null === $allowed_by_site ) {
				// Core's own escape hatch for wp_safe_remote_*(), so hosts a
				// site already allows keep working.
				$allowed_by_site = (bool) apply_filters( 'http_request_host_is_external', false, $host, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			}
			if ( ! $allowed_by_site ) {
				self::$last_error = 'blocked';
				return null;
			}
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		self::$last_error = '';

		return [
			'url'  => $url,
			'host' => $host,
			'port' => $port,
			'ip'   => $ips[0],
		];
	}

	/**
	 * Host in the ASCII form WordPress connects to (internationalised names
	 * are converted to punycode, as the Requests library does).
	 *
	 * @param string $host Host.
	 * @return string|null Null when it cannot be converted.
	 */
	private static function to_ascii_host( $host ) {
		if ( ! preg_match( '/[^\x20-\x7e]/', $host ) ) {
			return $host;
		}

		try {
			if ( class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
				return strtolower( \WpOrg\Requests\IdnaEncoder::encode( $host ) );
			}
			if ( class_exists( '\Requests_IDNAEncoder' ) ) {
				return strtolower( \Requests_IDNAEncoder::encode( $host ) );
			}
		} catch ( \Exception $e ) {
			return null;
		}

		return null;
	}

	/**
	 * Whether an IP address is a cloud metadata endpoint.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	private static function is_metadata_ip( $ip ) {
		$ip       = trim( (string) $ip, '[] ' );
		$embedded = false !== strpos( $ip, ':' ) ? self::embedded_ipv4( $ip ) : null;
		$ip       = null !== $embedded ? $embedded : $ip;

		foreach ( self::$metadata_ranges as $cidr ) {
			if ( self::ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve a host (or IP literal, including decimal/octal/hex IPv4 forms)
	 * to all of its A and AAAA addresses.
	 *
	 * @param string $host Host.
	 * @return string[]
	 */
	private static function resolve_host( $host ) {
		$normalized = self::normalize_ipv4_literal( $host );
		if ( null !== $normalized ) {
			return [ $normalized ];
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return [ $host ];
		}

		$ips = gethostbynamel( $host );
		$ips = is_array( $ips ) ? $ips : [];

		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					if ( ! empty( $record['ipv6'] ) ) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}

		return array_values( array_unique( $ips ) );
	}

	/**
	 * Normalise decimal, octal and hex IPv4 literals (2130706433, 0177.0.0.1,
	 * 0x7f.0.0.1) to dotted-quad form.
	 *
	 * @param string $host Host.
	 * @return string|null
	 */
	private static function normalize_ipv4_literal( $host ) {
		// Every numeric form inet_aton() accepts: 1 to 4 parts, each decimal,
		// octal (leading 0) or hex (0x). The last part fills the remaining
		// bytes, so 127.1 is 127.0.0.1 and 0x7f000001 is 127.0.0.1.
		$parts = explode( '.', $host );
		$count = count( $parts );
		if ( $count < 1 || $count > 4 ) {
			return null;
		}

		$values = [];
		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^(0x[0-9a-f]*|0[0-7]*|[1-9][0-9]*)$/i', $part ) ) {
				return null;
			}
			if ( 0 === strncasecmp( $part, '0x', 2 ) ) {
				$value = '0x' === strtolower( $part ) ? 0 : hexdec( substr( $part, 2 ) );
			} elseif ( strlen( $part ) > 1 && '0' === $part[0] ) {
				$value = octdec( $part );
			} else {
				$value = (float) $part;
			}
			$values[] = (float) $value;
		}

		$last     = array_pop( $values );
		$last_max = pow( 256, 4 - count( $values ) ) - 1;
		if ( $last > $last_max ) {
			return null;
		}

		$octets = [];
		foreach ( $values as $value ) {
			if ( $value > 255 ) {
				return null;
			}
			$octets[] = (int) $value;
		}

		$tail = [];
		for ( $i = 4 - count( $octets ); $i > 0; $i-- ) {
			$tail[] = (int) fmod( $last, 256 );
			$last   = floor( $last / 256 );
		}

		return implode( '.', array_merge( $octets, array_reverse( $tail ) ) );
	}

	/**
	 * IPv4 address embedded in an IPv4-mapped (::ffff:0:0/96), IPv4-compatible,
	 * NAT64 (64:ff9b::/96) or 6to4 (2002::/16) IPv6 address.
	 *
	 * @param string $ip IPv6 address.
	 * @return string|null
	 */
	private static function embedded_ipv4( $ip ) {
		$binary = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged
		if ( false === $binary || 16 !== strlen( $binary ) ) {
			return null;
		}

		$v4 = null;
		if ( "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" === substr( $binary, 0, 12 )
			|| "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00" === substr( $binary, 0, 12 )
			|| "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00" === substr( $binary, 0, 12 ) ) {
			$v4 = substr( $binary, 12, 4 );
		} elseif ( "\x20\x02" === substr( $binary, 0, 2 ) ) {
			$v4 = substr( $binary, 2, 4 );
		}

		if ( null === $v4 ) {
			return null;
		}

		$text = inet_ntop( $v4 );
		return false !== $text ? $text : null;
	}

	/**
	 * Whether an IP address is inside a CIDR range of the same family.
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr Range, e.g. 10.0.0.0/8.
	 * @return bool
	 */
	private static function ip_in_cidr( $ip, $cidr ) {
		list( $subnet, $bits ) = explode( '/', $cidr );

		$ip_bin     = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged
		$subnet_bin = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged

		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}

		$bits  = (int) $bits;
		$bytes = (int) floor( $bits / 8 );

		if ( substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
			return false;
		}

		$remainder = $bits % 8;
		if ( 0 === $remainder ) {
			return true;
		}

		$mask = chr( ( 0xff << ( 8 - $remainder ) ) & 0xff );

		return ( $ip_bin[ $bytes ] & $mask ) === ( $subnet_bin[ $bytes ] & $mask );
	}
}
