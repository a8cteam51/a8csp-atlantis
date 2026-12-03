<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\Autoupdates;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins that must stay on the same major.minor version as each other.
 *
 * Some premium add-ons switch themselves off whenever their version stops matching the free
 * plugin's. MailPoet Premium does this on any major.minor difference, and every automation step it
 * provides then fails for good. MailPoet only offers the Premium version that matches the installed
 * MailPoet, so Premium can never update first: it can only follow. Once one plugin of a pair has
 * updated, the update that brings the other one level with it is a repair, and it should not wait.
 *
 * @since   1.6.0
 * @version 1.6.0
 */
class PluginPairs {

	/**
	 * Get the plugin pairs, as lists of two plugin basenames.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function get_pairs(): array {
		$pairs = array(
			array( 'mailpoet/mailpoet.php', 'mailpoet-premium/mailpoet-premium.php' ),
		);

		/**
		 * Filters the plugins that must stay on the same major.minor version as each other.
		 *
		 * @since 1.6.0
		 *
		 * @param array<int, array{0: string, 1: string}> $pairs Pairs of plugin basenames.
		 */
		$pairs = apply_filters( 'a8csp_atlantis_autoupdate_plugin_pairs', $pairs );

		if ( ! is_array( $pairs ) ) {
			return array();
		}

		$normalized_pairs = array();
		foreach ( $pairs as $pair ) {
			if ( ! is_array( $pair ) || 2 !== count( $pair ) ) {
				continue;
			}

			$pair = array_values( $pair );
			if ( ! is_string( $pair[0] ) || ! is_string( $pair[1] ) || $pair[0] === $pair[1] ) {
				continue;
			}

			$normalized_pairs[] = array( plugin_basename( $pair[0] ), plugin_basename( $pair[1] ) );
		}

		return $normalized_pairs;
	}

	/**
	 * Get the plugin a plugin is paired with.
	 *
	 * @param string $plugin_file Plugin basename.
	 *
	 * @return string|null The partner's basename, or null when the plugin is not paired.
	 */
	public static function get_partner( string $plugin_file ): ?string {
		$plugin_file = plugin_basename( $plugin_file );

		foreach ( self::get_pairs() as $pair ) {
			if ( $plugin_file === $pair[0] ) {
				return $pair[1];
			}

			if ( $plugin_file === $pair[1] ) {
				return $pair[0];
			}
		}

		return null;
	}

	/**
	 * Get the major.minor part of a version, e.g. `5.46` for `5.46.1`.
	 *
	 * @param string $version Version string.
	 *
	 * @return string
	 */
	public static function get_major_minor( string $version ): string {
		$parts = explode( '.', $version );

		return $parts[0] . '.' . ( $parts[1] ?? '0' );
	}

	/**
	 * Determine whether an update brings a paired plugin level with its partner again.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param string $new_version Version the plugin would update to.
	 *
	 * @return bool
	 */
	public static function is_catch_up( string $plugin_file, string $new_version ): bool {
		$plugin_file = plugin_basename( $plugin_file );
		$partner     = self::get_partner( $plugin_file );
		if ( null === $partner || '' === $new_version ) {
			return false;
		}

		$versions = self::get_active_versions( $plugin_file, $partner );
		if ( null === $versions ) {
			return false;
		}

		$partner_major_minor = self::get_major_minor( $versions[1] );

		return self::get_major_minor( $versions[0] ) !== $partner_major_minor
			&& self::get_major_minor( $new_version ) === $partner_major_minor;
	}

	/**
	 * Get the active pairs whose plugins are on different major.minor versions right now.
	 *
	 * @phpstan-impure
	 *
	 * @return array<int, array{plugin: string, version: string, partner: string, partner_version: string}>
	 */
	public static function get_mismatched_pairs(): array {
		$mismatched_pairs = array();

		foreach ( self::get_pairs() as $pair ) {
			$versions = self::get_active_versions( $pair[0], $pair[1] );

			if ( null !== $versions && self::get_major_minor( $versions[0] ) !== self::get_major_minor( $versions[1] ) ) {
				$mismatched_pairs[] = array(
					'plugin'          => $pair[0],
					'version'         => $versions[0],
					'partner'         => $pair[1],
					'partner_version' => $versions[1],
				);
			}
		}

		return $mismatched_pairs;
	}

	/**
	 * Determine whether WordPress currently offers an update that brings a mismatched pair level again.
	 *
	 * @phpstan-impure
	 *
	 * @return bool
	 */
	public static function has_catch_up_offer(): bool {
		$updates = get_site_transient( 'update_plugins' );
		if ( ! $updates instanceof \stdClass || ! isset( $updates->response ) || ! is_array( $updates->response ) ) {
			return false;
		}

		foreach ( self::get_mismatched_pairs() as $mismatch ) {
			foreach ( array( $mismatch['plugin'], $mismatch['partner'] ) as $plugin_file ) {
				$offer = $updates->response[ $plugin_file ] ?? null;

				if ( $offer instanceof \stdClass && '' !== (string) ( $offer->package ?? '' ) && self::is_catch_up( $plugin_file, (string) ( $offer->new_version ?? '' ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Get the installed versions of two plugins, when both are active.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param string $partner     Partner plugin basename.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function get_active_versions( string $plugin_file, string $partner ): ?array {
		if ( ! function_exists( 'get_plugins' ) ) {
			/* @phpstan-ignore requireOnce.fileNotFound */
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! is_plugin_active( $plugin_file ) || ! is_plugin_active( $partner ) ) {
			return null;
		}

		$installed_plugins = get_plugins();
		$version           = (string) ( $installed_plugins[ $plugin_file ]['Version'] ?? '' );
		$partner_version   = (string) ( $installed_plugins[ $partner ]['Version'] ?? '' );

		if ( '' === $version || '' === $partner_version ) {
			return null;
		}

		return array( $version, $partner_version );
	}
}
