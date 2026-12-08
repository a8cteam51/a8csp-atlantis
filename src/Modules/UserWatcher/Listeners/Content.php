<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Listeners;

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Records posts of every type (pages, media, menu items, revisions and so on), terms and comments
 * being created, changed and deleted.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class Content extends AbstractListener {
	// region FIELDS AND CONSTANTS

	/**
	 * The fields of terms that are about to be edited, by term ID.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $editing_terms = array();

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function register(): void {
		$this->listen( 'wp_after_insert_post', $this->post_saved( ... ), 4 );
		$this->listen( 'before_delete_post', $this->post_deleted( ... ), 2 );
		$this->listen( 'delete_attachment', $this->post_deleted( ... ), 2 );

		$this->listen( 'created_term', $this->term_created( ... ), 3 );
		$this->listen( 'edit_terms', $this->before_term_edit( ... ), 2 );
		$this->listen( 'edited_term', $this->term_edited( ... ), 3 );
		$this->listen( 'delete_term', $this->term_deleted( ... ), 4 );
		$this->listen( 'set_object_terms', $this->terms_assigned( ... ), 6 );

		$this->listen( 'wp_insert_comment', $this->comment_created( ... ), 2 );
		$this->listen( 'edit_comment', $this->comment_edited( ... ), 2 );
		$this->listen( 'transition_comment_status', $this->comment_status_changed( ... ), 3 );
		$this->listen( 'delete_comment', $this->comment_deleted( ... ), 2 );
	}

	// endregion

	// region HOOKS

	/**
	 * Records a post being created or changed. A change lists each field that differs, with the
	 * value before and after.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int           $post_id     The post ID.
	 * @param   \WP_Post      $post        The post as saved.
	 * @param   bool          $update      Whether an existing post was changed.
	 * @param   \WP_Post|null $post_before The post before the change.
	 *
	 * @return  void
	 */
	private function post_saved( int $post_id, \WP_Post $post, bool $update, ?\WP_Post $post_before ): void {
		if ( ! $this->recorder->is_watching() ) {
			return;
		}

		if ( ! $update || null === $post_before ) {
			$this->recorder->record( 'post.created', 'post', $post_id, self::sanitize_fields( self::get_post_fields( $post ) ) );
			return;
		}

		$this->recorder->record(
			'post.updated',
			'post',
			$post_id,
			array(
				'post_type' => $post->post_type,
				'changes'   => self::diff( self::get_post_fields( $post_before ), self::get_post_fields( $post ) ),
			)
		);
	}

	/**
	 * Records a post or attachment being deleted for good. Moving one to the trash is a change of
	 * status, which is recorded as an update.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int      $post_id The post ID.
	 * @param   \WP_Post $post    The post being deleted.
	 *
	 * @return  void
	 */
	private function post_deleted( int $post_id, \WP_Post $post ): void {
		if ( $this->recorder->is_watching() ) {
			$this->recorder->record( 'post.deleted', 'post', $post_id, self::sanitize_fields( self::get_post_fields( $post ) ) );
		}
	}

	/**
	 * Records a term being created.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int    $term_id  The term ID.
	 * @param   int    $tt_id    The term taxonomy ID.
	 * @param   string $taxonomy The taxonomy.
	 *
	 * @return  void
	 */
	private function term_created( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( $this->recorder->is_watching() ) {
			$this->recorder->record( 'term.created', 'term', $term_id, self::sanitize_fields( self::get_term_fields( $term_id, $taxonomy ) ) );
		}
	}

	/**
	 * Keeps the fields of a term that is about to be edited.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int    $term_id  The term ID.
	 * @param   string $taxonomy The taxonomy.
	 *
	 * @return  void
	 */
	private function before_term_edit( int $term_id, string $taxonomy ): void {
		if ( $this->recorder->is_watching() ) {
			$this->editing_terms[ $term_id ] = self::get_term_fields( $term_id, $taxonomy );
		}
	}

	/**
	 * Records a term being edited, listing each field that differs.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int    $term_id  The term ID.
	 * @param   int    $tt_id    The term taxonomy ID.
	 * @param   string $taxonomy The taxonomy.
	 *
	 * @return  void
	 */
	private function term_edited( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( ! $this->recorder->is_watching() ) {
			return;
		}

		$this->recorder->record(
			'term.updated',
			'term',
			$term_id,
			array(
				'taxonomy' => $taxonomy,
				'changes'  => self::diff( $this->editing_terms[ $term_id ] ?? array(), self::get_term_fields( $term_id, $taxonomy ) ),
			)
		);
		unset( $this->editing_terms[ $term_id ] );
	}

	/**
	 * Records a term being deleted.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int    $term_id      The term ID.
	 * @param   int    $tt_id        The term taxonomy ID.
	 * @param   string $taxonomy     The taxonomy.
	 * @param   mixed  $deleted_term The term as it was, or an error if it could not be read.
	 *
	 * @return  void
	 */
	private function term_deleted( int $term_id, int $tt_id, string $taxonomy, mixed $deleted_term ): void {
		$fields = $deleted_term instanceof \WP_Term ? get_object_vars( $deleted_term ) : array( 'taxonomy' => $taxonomy );

		$this->recorder->record( 'term.deleted', 'term', $term_id, self::sanitize_fields( $fields ) );
	}

	/**
	 * Records the terms on a post (or another kind of object) being changed.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int                      $object_id  The ID of the post or other object.
	 * @param   array<int|string, mixed> $terms      The terms that were asked for.
	 * @param   array<int|string, mixed> $tt_ids     The term taxonomy IDs now assigned.
	 * @param   string                   $taxonomy   The taxonomy.
	 * @param   bool                     $append     Whether the terms were added to the existing ones.
	 * @param   array<int|string, mixed> $old_tt_ids The term taxonomy IDs assigned before.
	 *
	 * @return  void
	 */
	private function terms_assigned( int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ): void {
		$old = array_map( 'intval', array_values( $old_tt_ids ) );
		$new = array_map( 'intval', array_values( $tt_ids ) );
		sort( $old );
		sort( $new );

		// When terms are added to the ones already there, core does not say which those were, and
		// lists a term that was already assigned along with the new ones.
		$data = $append ? array( 'added_term_taxonomy_ids' => $new ) : array(
			'old_term_taxonomy_ids' => $old,
			'new_term_taxonomy_ids' => $new,
		);
		if ( ( $append && array() === $new ) || ( ! $append && $old === $new ) ) {
			return;
		}

		$this->recorder->record( 'term.assigned', self::is_post_taxonomy( $taxonomy ) ? 'post' : 'object', $object_id, array( 'taxonomy' => $taxonomy ) + $data );
	}

	/**
	 * Records a comment being created.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int         $comment_id The comment ID.
	 * @param   \WP_Comment $comment    The comment.
	 *
	 * @return  void
	 */
	private function comment_created( int $comment_id, \WP_Comment $comment ): void {
		$this->recorder->record( 'comment.created', 'comment', $comment_id, self::sanitize_fields( self::get_comment_fields( $comment ) ) );
	}

	/**
	 * Records a comment being edited.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int                  $comment_id The comment ID.
	 * @param   array<string, mixed> $data       The comment fields as saved.
	 *
	 * @return  void
	 */
	private function comment_edited( int $comment_id, array $data ): void {
		$this->recorder->record( 'comment.updated', 'comment', $comment_id, self::sanitize_fields( $data ) );
	}

	/**
	 * Records a comment being approved, unapproved, marked as spam or moved to the trash.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string      $new_status The status after.
	 * @param   string      $old_status The status before.
	 * @param   \WP_Comment $comment    The comment.
	 *
	 * @return  void
	 */
	private function comment_status_changed( string $new_status, string $old_status, \WP_Comment $comment ): void {
		$this->recorder->record(
			'comment.status_changed',
			'comment',
			(int) $comment->comment_ID,
			array(
				'old' => $old_status,
				'new' => $new_status,
			)
		);
	}

	/**
	 * Records a comment being deleted for good.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int         $comment_id The comment ID.
	 * @param   \WP_Comment $comment    The comment being deleted.
	 *
	 * @return  void
	 */
	private function comment_deleted( int $comment_id, \WP_Comment $comment ): void {
		$this->recorder->record( 'comment.deleted', 'comment', $comment_id, self::sanitize_fields( self::get_comment_fields( $comment ) ) );
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the stored fields of a post, leaving out the ones that change on every save.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   \WP_Post $post The post.
	 *
	 * @return  array<string, mixed>
	 */
	private static function get_post_fields( \WP_Post $post ): array {
		$fields = array_diff_key( get_object_vars( $post ), array_flip( array( 'ID', 'filter', 'post_modified', 'post_modified_gmt' ) ) );

		// A revision or an autosave repeats the content of the post it belongs to, whose own
		// change is recorded in full, so its content is stored as a length and a hash.
		if ( 'revision' === $post->post_type ) {
			$fields['post_content'] = array(
				'bytes' => strlen( $post->post_content ),
				'sha1'  => sha1( $post->post_content ),
			);
		}

		return $fields;
	}

	/**
	 * Returns the stored fields of a term.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int    $term_id  The term ID.
	 * @param   string $taxonomy The taxonomy.
	 *
	 * @return  array<string, mixed>
	 */
	private static function get_term_fields( int $term_id, string $taxonomy ): array {
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return array( 'taxonomy' => $taxonomy );
		}

		return array_intersect_key( get_object_vars( $term ), array_flip( array( 'name', 'slug', 'taxonomy', 'description', 'parent' ) ) );
	}

	/**
	 * Returns the stored fields of a comment.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   \WP_Comment $comment The comment.
	 *
	 * @return  array<string, mixed>
	 */
	private static function get_comment_fields( \WP_Comment $comment ): array {
		return array_intersect_key(
			$comment->to_array(),
			array_flip( array( 'comment_post_ID', 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_content', 'comment_approved', 'comment_type', 'comment_parent', 'user_id' ) )
		);
	}

	/**
	 * Lists the fields that differ between two versions of something, with the value before and
	 * after.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<string, mixed> $before The fields before.
	 * @param   array<string, mixed> $after  The fields after.
	 *
	 * @return  array<string, array{old: mixed, new: mixed}>
	 */
	private static function diff( array $before, array $after ): array {
		$changes = array();

		foreach ( $after as $field => $value ) {
			$old = $before[ $field ] ?? null;
			if ( $old !== $value ) {
				$changes[ $field ] = array(
					'old' => Sanitizer::value( $old, $field ),
					'new' => Sanitizer::value( $value, $field ),
				);
			}
		}

		return $changes;
	}

	/**
	 * Sanitizes each field on its own, so that one long field does not truncate the rest.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<string, mixed> $fields The fields.
	 *
	 * @return  array<string, mixed>
	 */
	private static function sanitize_fields( array $fields ): array {
		foreach ( $fields as $field => $value ) {
			$fields[ $field ] = Sanitizer::value( $value, (string) $field );
		}

		return $fields;
	}

	/**
	 * Checks whether a taxonomy is only used on posts, so that its assignments can be filed under
	 * the post.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $taxonomy The taxonomy.
	 *
	 * @return  bool
	 */
	private static function is_post_taxonomy( string $taxonomy ): bool {
		$taxonomy_object = get_taxonomy( $taxonomy );

		return false !== $taxonomy_object && array() === array_diff( (array) $taxonomy_object->object_type, get_post_types() );
	}

	// endregion
}
