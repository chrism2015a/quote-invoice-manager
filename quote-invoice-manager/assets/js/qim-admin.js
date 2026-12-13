/* global qimAdmin, jQuery */
jQuery( function ( $ ) {
	'use strict';

	/**
	 * Build a new line item row for a given items table.
	 *
	 * @param {string} prefix Field prefix ('qim' or 'qim_inv').
	 * @param {Object} data   Optional {description, qty, price, product_id}.
	 * @return {jQuery} The new row.
	 */
	function buildRow( prefix, data ) {
		data = data || {};
		var row =
			'<tr>' +
			'<td><input type="text" name="' + prefix + '_item_desc[]" value="' + ( data.description || '' ).replace( /"/g, '&quot;' ) + '" class="widefat" /></td>' +
			'<td><input type="number" step="any" min="0" name="' + prefix + '_item_qty[]" value="' + ( data.qty != null ? data.qty : 1 ) + '" class="small-text" /></td>' +
			'<td><input type="number" step="any" min="0" name="' + prefix + '_item_price[]" value="' + ( data.price != null ? data.price : 0 ) + '" class="small-text" /></td>' +
			'<td><input type="hidden" name="' + prefix + '_item_product[]" value="' + ( data.product_id || 0 ) + '" class="qim-product-id" />' +
			'<span class="qim-source-label">' + ( data.product_id ? qimAdmin.sourceCatalogue : qimAdmin.sourceCustom ) + '</span></td>' +
			'<td><button type="button" class="button qim-remove-item">&times;</button></td>' +
			'</tr>';
		return $( row );
	}

	function tableFor( prefix ) {
		return $( '.qim-items[data-prefix="' + prefix + '"]' );
	}

	// Add a blank custom item row (quote + invoice editors).
	$( document ).on( 'click', '#qim-add-item, #qim-inv-add-item', function () {
		var prefix = $( this ).closest( 'td' ).find( '.qim-items' ).data( 'prefix' ) || 'qim';
		tableFor( prefix ).find( 'tbody' ).append( buildRow( prefix ) );
	} );

	// Remove a line item row (keeps at least one).
	$( document ).on( 'click', '.qim-remove-item', function () {
		var $table = $( this ).closest( 'table' );
		var $rows = $table.find( 'tbody tr' );
		if ( $rows.length > 1 ) {
			$( this ).closest( 'tr' ).remove();
		} else {
			$rows.find( 'input' ).val( function ( i, v ) {
				if ( i === 0 ) return '';
				if ( i === 1 ) return 1;
				if ( i === 2 ) return 0;
				return v;
			} );
			$rows.find( '.qim-source-label' ).text( qimAdmin.sourceCustom );
		}
	} );

	// Generate invoice from an approved quote.
	$( document ).on( 'click', '.qim-generate-invoice', function () {
		if ( ! window.confirm( qimAdmin.confirmInvoice ) ) {
			return;
		}
		var $btn = $( this );
		var $form = $( '<form>', { method: 'post', action: '' } );
		$( '<input>', { type: 'hidden', name: 'qim_generate_invoice', value: '1' } ).appendTo( $form );
		$( '<input>', { type: 'hidden', name: 'quote_id', value: $btn.data( 'quote' ) } ).appendTo( $form );
		$( '<input>', { type: 'hidden', name: '_wpnonce', value: qimAdmin.invoiceNonce } ).appendTo( $form );
		$form.appendTo( 'body' ).trigger( 'submit' );
	} );

	/* ------------------------------------------------------------------
	 * Catalogue product picker modal
	 * ---------------------------------------------------------------- */

	var $modal = null;

	function ensureModal() {
		if ( $modal ) {
			return $modal;
		}
		$modal = $(
			'<div class="qim-modal-backdrop" style="display:none;">' +
				'<div class="qim-modal">' +
					'<div class="qim-modal-head">' +
						'<strong>' + qimAdmin.modalTitle + '</strong>' +
						'<button type="button" class="qim-modal-close button-link">&times;</button>' +
					'</div>' +
					'<div class="qim-modal-search">' +
						'<input type="text" class="qim-modal-input regular-text" placeholder="' + qimAdmin.searchPlaceholder + '" />' +
					'</div>' +
					'<div class="qim-modal-results"></div>' +
				'</div>' +
			'</div>'
		);
		$( 'body' ).append( $modal );

		$modal.on( 'click', '.qim-modal-close', function () {
			$modal.hide();
		} );

		var timer = null;
		$modal.on( 'keyup', '.qim-modal-input', function () {
			clearTimeout( timer );
			var term = $( this ).val();
			timer = setTimeout( function () {
				searchCatalogue( term );
			}, 300 );
		} );

		return $modal;
	}

	function searchCatalogue( term ) {
		var $results = ensureModal().find( '.qim-modal-results' );
		$results.html( '<p class="qim-modal-loading">' + qimAdmin.searching + '</p>' );

		$.getJSON( qimAdmin.ajaxUrl, { action: 'qim_catalogue_search', term: term } )
			.done( function ( res ) {
				$results.empty();
				var items = ( res && res.data ) || [];
				if ( ! items.length ) {
					$results.append( '<p>' + qimAdmin.noResults + '</p>' );
					return;
				}
				$( '<ul>', { class: 'qim-modal-list' } ).appendTo( $results );
				$.each( items, function ( _, product ) {
					var $li = $( '<li>' ).append(
						$( '<button type="button" class="button-link qim-pick-product">' )
							.text( product.name + ' — ' + product.price )
							.data( 'product', product )
					);
					$results.find( '.qim-modal-list' ).append( $li );
				} );
			} )
			.fail( function () {
				$results.html( '<p>' + qimAdmin.searchError + '</p>' );
			} );
	}

	// Open the picker for the right items table.
	$( document ).on( 'click', '.qim-open-catalogue', function () {
		var prefix = $( this ).data( 'target' ) || 'qim';
		ensureModal().show();
		searchCatalogue( '' );
		$modal.data( 'prefix', prefix );
	} );

	// Pick a product → append row to the target table.
	$( document ).on( 'click', '.qim-pick-product', function () {
		var product = $( this ).data( 'product' );
		var prefix = $modal.data( 'prefix' ) || 'qim';
		tableFor( prefix ).find( 'tbody' ).append(
			buildRow( prefix, {
				description: product.name,
				qty: 1,
				price: product.price,
				product_id: product.id,
			} )
		);
		$modal.hide();
	} );
} );