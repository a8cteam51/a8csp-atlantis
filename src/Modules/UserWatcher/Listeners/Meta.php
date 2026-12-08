<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Listeners;

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Records post, user, term and comment meta being added, changed and deleted, with the values
 * before and after.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class Meta extends AbstractListener {
	// region FIELDS AND CONSTANTS

	/**
	 * The kinds of object whose meta is recorded.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string[]
	 */
	private const META_TYPES = array( 'post', 'user', 'term', 'comment' );

	/**
	 * Meta keys WordPress rewrites constantly as a side effect.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string[]
	 */
	private const IGNORED_KEYS = array( '_edit_lock' );

	/**
	 * The values of meta that is about to be changed or deleted.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var array<string, mixed>
	 */
	private array $before = array();

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function register(): void {
		foreach ( self::META_TYPES as $type ) {
			$this->listen( "added_{$type}_meta", fn( $meta_id, $object_id, $key, $value ) => $this->added( $type, (int) $object_id, (string) $key, $value ), 4 );
			$this->listen( "update_{$type}_meta", fn( $meta_id, $object_id, $key ) => $this->remember( $type, (int) $object_id, (string) $key ), 3 );
			$this->listen( "updated_{$type}_meta", fn( $meta_id, $object_id, $key, $value ) => $this->changed( 'meta.updated', $type, (int) $object_id, (string) $key, array( 'new' => Sanitizer::value( $value, (string) $key ) ) ), 4 );
			$this->listen( "delete_{$type}_meta", fn( $meta_ids, $object_id, $key, $value ) => $this->remember( $type, (int) $object_id, (string) $key, $value ), 4 );
			$this->listen( "deleted_{$type}_meta", fn( $meta_ids, $object_id, $key ) => $this->changed( 'meta.deleted', $type, (int) $object_id, (string) $key ), 3 );
		}
	}

	// endregion

	// region HELPERS

	/**
	 * Keeps the value of meta that is about to be changed or deleted.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $type      The kind of object the meta belongs to.
	 * @param   int    $object_id The ID of the object. Zero when meta is deleted from every object at once.
	 * @param   string $key       The meta key.
	 * @param   mixed  $only      The one value being deleted, when only the rows holding it are.
	 *
	 * @return  void
	 */
	private function remember( string $type, int $object_id, string $key, mixed $only = '' ): void {
		// What was kept for a change that then did not happen must not be reported with this one.
		unset( $this->before[ "$type:$object_id:$key" ] );

		if ( 0 === $object_id || in_array( $key, self::IGNORED_KEYS, true ) || ! $this->recorder->is_watching() ) {
			return;
		}
		if ( ! in_array( $only, array( '', null, false ), true ) ) {
			$this->before[ "$type:$object_id:$key" ] = $only;
			return;
		}

		$values = get_metadata( $type, $object_id, $key, false );
		if ( is_array( $values ) && array() !== $values ) {
			$this->before[ "$type:$object_id:$key" ] = 1 === count( $values ) ? reset( $values ) : $values;
		}
	}

	/**
	 * Records meta being added. There was no value before, so one kept for a change that then
	 * did not happen is dropped rather than reported.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $type      The kind of object the meta belongs to.
	 * @param   int    $object_id The ID of the object.
	 * @param   string $key       The meta key.
	 * @param   mixed  $value     The value added.
	 *
	 * @return  void
	 */
	private function added( string $type, int $object_id, string $key, mixed $value ): void {
		unset( $this->before[ "$type:$object_id:$key" ] );

		$this->changed( 'meta.added', $type, $object_id, $key, array( 'new' => Sanitizer::value( $value, $key ) ) );
	}

	/**
	 * Records a meta change.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string               $event     What happened.
	 * @param   string               $type      The kind of object the meta belongs to.
	 * @param   int                  $object_id The ID of the object.
	 * @param   string               $key       The meta key.
	 * @param   array<string, mixed> $data      The value after, if there is one.
	 *
	 * @return  void
	 */
	private function changed( string $event, string $type, int $object_id, string $key, array $data = array() ): void {
		if ( in_array( $key, self::IGNORED_KEYS, true ) ) {
			return;
		}

		$data   = array( 'key' => $key ) + $data;
		$before = "$type:$object_id:$key";
		if ( array_key_exists( $before, $this->before ) ) {
			$data['old'] = Sanitizer::value( $this->before[ $before ], $key );
			unset( $this->before[ $before ] );
		}

		$this->recorder->record( $event, $type, $object_id, $data );
	}

	// endregion
}
