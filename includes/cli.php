<?php
/**
 * WP-CLI commands: wp varconv combine | make-simple | undo | trash-originals | restore-original.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Combines simple products into variable products, or undoes conversions, from the command line.
 */
class Varconv_CLI_Command {

	/**
	 * Creates a variable product from groups the scan proposes, as the admin page's Create would with the proposed
	 * name, attribute and labels. Members unchecked on the admin page are left out. Groups that need a label
	 * are skipped for review on the admin page.
	 *
	 * ## OPTIONS
	 *
	 * [<key>...]
	 * : Keys of the groups to create (the key is shown with --dry-run).
	 *
	 * [--all]
	 * : Create every group the scan proposes, instead of the keys given.
	 *
	 * [--dry-run]
	 * : List what would be created, and change nothing.
	 *
	 * [--limit=<n>]
	 * : Create at most this many groups.
	 *
	 * [--min-size=<n>]
	 * : Only groups of at least this many products.
	 * ---
	 * default: 2
	 * ---
	 *
	 * [--skip=<kinds>]
	 * : Leave out groups with these warnings, comma separated: dupes, label, long, noprice, price, cats.
	 *
	 * ## EXAMPLES
	 *
	 *     wp varconv combine --all --dry-run
	 *     wp varconv combine --all --min-size=3 --skip=price,cats
	 *     wp varconv combine 3f2a9c81d0e4
	 *
	 * @param string[] $args
	 * @param array    $options
	 */
	public function combine( $args, $options ) {
		$all = ! empty( $options['all'] );
		if ( ! $all && ! $args ) {
			WP_CLI::error( 'Give the keys of the groups to create, or --all.' );
		}
		$dry = ! empty( $options['dry-run'] );
		$min = max( 2, (int) ( $options['min-size'] ?? 2 ) );
		varconv_candidates( true );
		$collections = varconv_bulk_candidates( $min, array_filter( array_map( 'trim', explode( ',', (string) ( $options['skip'] ?? '' ) ) ) ) );
		if ( ! $all ) {
			$collections = array_values( array_filter( $collections, static fn( $c ) => in_array( $c['key'], $args, true ) ) );
			$missing = array_diff( $args, array_column( $collections, 'key' ) );
			if ( $missing ) {
				WP_CLI::warning( 'Not found (already created, dismissed or filtered out): ' . implode( ', ', $missing ) );
			}
		}
		if ( isset( $options['limit'] ) ) {
			$collections = array_slice( $collections, 0, max( 1, (int) $options['limit'] ) );
		}
		if ( ! $dry && ! varconv_lock() ) {
			WP_CLI::error( 'Another bulk run (here or on the admin page) is creating products; wait for it to finish.' );
		}
		$counts = array( 'made' => 0, 'would' => 0, 'skip' => 0, 'failed' => 0 );
		try {
			foreach ( $collections as $c ) {
				$result = varconv_convert( $c, $dry );
				++$counts[ $result['status'] ];
				$line = implode( "\t", array_filter( array(
					strtoupper( $result['status'] ),
					$result['id'] ? (string) $result['id'] : '',
					$c['key'],
					$c['sku'],
					$c['name'],
					$c['attribute'] . ': ' . implode( ' / ', array_column( $c['members'], 'label' ) ),
					$result['message'],
				), 'strlen' ) );
				'failed' === $result['status'] ? WP_CLI::warning( $line ) : WP_CLI::log( $line );
				if ( ! $dry ) {
					varconv_lock_renew();
				}
			}
		} finally {
			if ( ! $dry ) {
				varconv_unlock();
			}
		}
		$summary = sprintf(
			'%d %s, %d skipped (need a label on the admin page), %d failed, of %d groups.',
			$dry ? $counts['would'] : $counts['made'],
			$dry ? 'would be created' : 'created',
			$counts['skip'],
			$counts['failed'],
			count( $collections )
		);
		$counts['failed'] ? WP_CLI::error( $summary ) : WP_CLI::success( $summary );
	}

	/**
	 * Makes variations into simple products while the rest of each variable product stays variable, as Make simple
	 * product on the admin page does. A variation Combine made shows its original simple product again; any other
	 * gets a new simple product. The variations are disabled.
	 *
	 * ## OPTIONS
	 *
	 * <variation-id>...
	 * : IDs of the variations.
	 *
	 * ## EXAMPLES
	 *
	 *     wp varconv make-simple 1236
	 *
	 * @subcommand make-simple
	 * @param string[] $args
	 */
	public function make_simple( $args ) {
		$by_parent = array();
		foreach ( array_map( 'intval', $args ) as $id ) {
			$by_parent[ (int) wp_get_post_parent_id( $id ) ][ $id ] = '';
		}
		$done = 0;
		foreach ( $by_parent as $parent => $names ) {
			try {
				foreach ( varconv_take_out( $parent, $names ) as $simple ) {
					WP_CLI::log( sprintf( "MADE\t%d\t%s", $simple, get_post_field( 'post_title', $simple, 'raw' ) ) );
					++$done;
				}
			} catch ( RuntimeException $e ) {
				WP_CLI::warning( implode( ',', array_keys( $names ) ) . "\t" . varconv_message( $e ) );
			}
		}
		$summary = sprintf( 'Made %d of %d variations simple.', $done, count( $args ) );
		$done < count( $args ) ? WP_CLI::error( $summary ) : WP_CLI::success( $summary );
	}

	/**
	 * Undoes conversions, as the admin page's Undo does. For a variable product made by combining, deletes it and shows
	 * its simple products again; for a split variable product, deletes the simple products made from it and shows it again.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : IDs of the variable products to undo, or of simple products made by make-simple.
	 *
	 * [--all]
	 * : Undo every conversion, in both directions.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp varconv undo 1234
	 *     wp varconv undo --all --yes
	 *
	 * @param string[] $args
	 * @param array    $options
	 */
	public function undo( $args, $options ) {
		$ids = ! empty( $options['all'] ) ? array_merge( varconv_taken_list(), varconv_created(), varconv_split_list() ) : array_map( 'intval', $args );
		if ( ! $ids ) {
			WP_CLI::error( empty( $options['all'] ) ? 'Give the IDs of the products to undo, or --all.' : 'Nothing to undo.' );
		}
		WP_CLI::confirm( sprintf( 'Undo %d conversions?', count( $ids ) ), $options );
		$done = 0;
		foreach ( $ids as $id ) {
			try {
				if ( '' !== (string) get_post_meta( $id, VARCONV_TAKEN_META, true ) ) {
					WP_CLI::log( sprintf( "UNDONE\t%d\tmade simple; variation %d enabled again", $id, varconv_take_out_undo( $id ) ) );
				} elseif ( '' !== (string) get_post_meta( $id, VARCONV_META, true ) ) {
					WP_CLI::log( sprintf( "UNDONE\t%d\tcombined; %d simple products visible again", $id, varconv_undo( $id ) ) );
				} else {
					WP_CLI::log( sprintf( "UNDONE\t%d\tsplit; %d simple products deleted", $id, varconv_split_undo( $id ) ) );
				}
				++$done;
			} catch ( RuntimeException $e ) {
				WP_CLI::warning( $id . "\t" . $e->getMessage() );
			}
		}
		$summary = sprintf( 'Undid %d of %d conversions.', $done, count( $ids ) );
		$done < count( $ids ) ? WP_CLI::error( $summary ) : WP_CLI::success( $summary );
	}

	/**
	 * Moves the hidden original simple products of combined variable products to the Trash. Their reviews move to the
	 * variable product and their old URLs keep redirecting to it. A copy of each is kept, so the combine can be undone
	 * even after the Trash is emptied. For a product that was split, moves the hidden variable product itself. New
	 * conversions do this themselves. Refuses when the Trash is turned off.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : IDs of variable products that were combined or split here.
	 *
	 * [--all]
	 * : Every conversion that still has hidden originals.
	 *
	 * [--yes]
	 * : Do not ask first.
	 *
	 * ## EXAMPLES
	 *
	 *     wp varconv trash-originals 1234
	 *     wp varconv trash-originals --all --yes
	 *
	 * @param string[] $args
	 * @param array    $options
	 */
	public function trash_originals( $args, $options ) {
		$all = ! empty( $options['all'] );
		$ids = $all ? array_values( array_merge( array_filter( varconv_created(), static fn( $id ) => (bool) varconv_originals( $id )['hidden'] ), array_filter( varconv_split_list(), 'varconv_split_hidden' ) ) ) : array_map( 'intval', $args );
		if ( ! $ids ) {
			WP_CLI::error( $all ? 'No conversion has hidden originals.' : 'Give the IDs of combined or split variable products, or --all.' );
		}
		WP_CLI::confirm( sprintf( 'Move the hidden originals of %d conversions to the Trash?', count( $ids ) ), $options );
		$done = 0;
		foreach ( $ids as $id ) {
			try {
				WP_CLI::log( sprintf( "TRASHED\t%d\t%d originals", $id, varconv_trash_originals( $id ) ) );
				++$done;
			} catch ( RuntimeException $e ) {
				WP_CLI::warning( $id . "\t" . $e->getMessage() );
			}
		}
		$summary = sprintf( 'Moved the originals of %d of %d conversions to the Trash.', $done, count( $ids ) );
		$done < count( $ids ) ? WP_CLI::error( $summary ) : WP_CLI::success( $summary );
	}

	/**
	 * Brings back originals whose combined product was deleted by hand, so there is nothing left to undo: from the
	 * Trash, or rebuilt from the copy the plugin keeps. For a combined product that still exists, use undo.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : IDs the simple products had. Without any, lists the copies kept for combined products that were deleted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp varconv restore-original
	 *     wp varconv restore-original 1201 1202
	 *
	 * @subcommand restore-original
	 * @param string[] $args
	 */
	public function restore_original( $args ) {
		global $wpdb;
		if ( ! $args ) {
			$rows = VARCONV_COPIES_VERSION === get_option( VARCONV_COPIES_OPTION ) ? $wpdb->get_results( $wpdb->prepare( "SELECT c.product_id, c.sku, c.name FROM %i c LEFT JOIN {$wpdb->posts} p ON p.ID = c.parent_id AND p.post_type = 'product' WHERE p.ID IS NULL AND c.kind = '' ORDER BY c.product_id", varconv_copies_table() ) ) : array(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( $rows as $row ) {
				WP_CLI::log( implode( "\t", array( $row->product_id, $row->sku, $row->name ) ) );
			}
			WP_CLI::success( sprintf( '%d copies of products whose combined product was deleted.', count( $rows ) ) );
			return;
		}
		$done = 0;
		foreach ( array_map( 'intval', $args ) as $id ) {
			try {
				WP_CLI::log( sprintf( "RESTORED\t%d", varconv_restore_original( $id ) ) );
				++$done;
			} catch ( RuntimeException $e ) {
				WP_CLI::warning( $id . "\t" . varconv_message( $e ) );
			}
		}
		$summary = sprintf( 'Restored %d of %d products.', $done, count( $args ) );
		$done < count( $args ) ? WP_CLI::error( $summary ) : WP_CLI::success( $summary );
	}
}

WP_CLI::add_command( 'varconv', 'Varconv_CLI_Command' );
