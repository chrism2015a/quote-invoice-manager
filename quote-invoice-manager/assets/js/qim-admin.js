/* global qimAdmin, jQuery */
jQuery( function ( $ ) {
	'use strict';

	// Add a new line item row in the quote editor.
	$( document ).on( 'click', '#qim-add-item', function () {
		var row =
			'<tr>' +
			'<td><input type="text" name="qim_item_desc[]" value="" class="widefat" /></td>' +
			'<td><input type="number" step="any" min="0" name="qim_item_qty[]" value="1" class="small-text" /></td>' +
			'<td><input type="number" step="any" min="0" name="qim_item_price[]" value="0" class="small-text" /></td>' +
			'<td><button type="button" class="button qim-remove-item">&times;</button></td>' +
			'</tr>';
		$( '.qim-items tbody' ).append( row );
	} );

	// Remove a line item row.
	$( document ).on( 'click', '.qim-remove-item', function () {
		var $rows = $( '.qim-items tbody tr' );
		if ( $rows.length > 1 ) {
			$( this ).closest( 'tr' ).remove();
		} else {
			$( '.qim-items tbody input' ).val( function ( i, v ) {
				return i === 1 ? 1 : i === 2 ? 0 : '';
			} );
		}
	} );

	// Generate invoice from an approved quote.
	$( document ).on( 'click', '.qim-generate-invoice', function () {
		if ( ! window.confirm( qimAdmin.confirmInvoice ) ) {
			return;
		}
		var $btn = $( this );
		var $form = $( '<form>', {
			method: 'post',
			action: '',
		} );
		$( '<input>', { type: 'hidden', name: 'qim_generate_invoice', value: '1' } ).appendTo( $form );
		$( '<input>', { type: 'hidden', name: 'quote_id', value: $btn.data( 'quote' ) } ).appendTo( $form );
		$( '<input>', { type: 'hidden', name: '_wpnonce', value: qimAdmin.invoiceNonce } ).appendTo( $form );
		$form.appendTo( 'body' ).trigger( 'submit' );
	} );
} );