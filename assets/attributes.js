/* Product edit screen > Attributes: rename one value of an attribute on the product and all its variations (includes/admin-attributes.php). */
/* global jQuery, varconvAttributes, woocommerce_admin_meta_boxes */
jQuery( function ( $ ) {
	var row = '.varconv-values li';

	function message( $values, text, error ) {
		$values.find( '.varconv-values-message' ).toggleClass( 'is-error', !! error ).text( text );
	}

	function close( $row ) {
		$row.find( '.varconv-value-edit' ).remove();
		$row.children().show();
	}

	function open( $row ) {
		var value = $row.attr( 'data-value' );
		$row.siblings().each( function () {
			close( $( this ) );
		} );
		message( $row.closest( '.varconv-values' ), '' );
		$row.children().hide();
		// No name, so the product form does not send it.
		$( '<input type="text" class="varconv-value-edit varconv-value-input">' ).val( value ).attr( 'aria-label', varconvAttributes.label.replace( '%s', function () { return value; } ) ).appendTo( $row ).trigger( 'focus' ).trigger( 'select' );
		$( '<button type="button" class="button varconv-value-edit varconv-value-save"></button>' ).text( varconvAttributes.save ).appendTo( $row );
		$( '<button type="button" class="button-link varconv-value-edit varconv-value-cancel"></button>' ).text( varconvAttributes.cancel ).appendTo( $row );
	}

	/* What the page already shows takes the new value too, so saving the product does not bring the old one back and
	   changes not saved yet are kept. */
	function updatePage( $row, key, from, to ) {
		var $list = $row.closest( '.woocommerce_attribute' ).find( 'textarea[name^="attribute_values"]' );
		$list.val( $.map( $list.val().split( '|' ), function ( value ) {
			value = value.trim();
			return value === from ? to : value;
		} ).join( ' | ' ) );
		$( '#variable_product_options select' ).filter( function () {
			return this.name === 'default_attribute_' + key || 0 === this.name.indexOf( 'attribute_' + key + '[' );
		} ).each( function () {
			var $select = $( this );
			$select.find( 'option' ).filter( function () {
				return this.value === from;
			} ).val( to ).text( to );
			if ( String( $select.attr( 'data-current' ) ) === from ) {
				$select.attr( 'data-current', to ).data( 'current', to );
			}
		} );
		$row.attr( 'data-value', to ).find( '.varconv-value-name' ).text( to );
		$row.find( '.varconv-value-rename' ).attr( 'aria-label', varconvAttributes.rename.replace( '%s', function () { return to; } ) );
	}

	function save( $row ) {
		var $values = $row.closest( '.varconv-values' );
		var $edit = $row.find( '.varconv-value-edit' );
		var from = $row.attr( 'data-value' );
		var key = $values.attr( 'data-key' );
		if ( $edit.prop( 'disabled' ) ) {
			return;
		}
		if ( $edit.filter( 'input' ).val().trim() === from ) {
			close( $row );
			$row.find( '.varconv-value-rename' ).trigger( 'focus' );
			return;
		}
		$edit.prop( 'disabled', true );
		message( $values, '' );
		window.wp.apiFetch( {
			path: '/varconv/v1/products/' + woocommerce_admin_meta_boxes.post_id + '/rename-value',
			method: 'POST',
			data: { key: key, from: from, to: $edit.filter( 'input' ).val() },
		} ).then( function ( done ) {
			updatePage( $row, key, from, done.value );
			close( $row );
			$row.find( '.varconv-value-rename' ).trigger( 'focus' );
			message( $values, done.message );
		} ).catch( function ( error ) {
			$edit.prop( 'disabled', false );
			$edit.filter( 'input' ).trigger( 'focus' );
			message( $values, error && error.code === 'varconv_failed' ? error.message : varconvAttributes.failed, true );
		} );
	}

	$( document )
		.on( 'click', row + ' .varconv-value-rename', function () {
			open( $( this ).closest( 'li' ) );
		} )
		.on( 'click', row + ' .varconv-value-save', function () {
			save( $( this ).closest( 'li' ) );
		} )
		.on( 'click', row + ' .varconv-value-cancel', function () {
			var $row = $( this ).closest( 'li' );
			close( $row );
			$row.find( '.varconv-value-rename' ).trigger( 'focus' );
		} )
		.on( 'keydown', row + ' .varconv-value-input', function ( event ) {
			if ( 'Enter' === event.key && ! event.originalEvent.isComposing ) {
				// Not the product form's Update.
				event.preventDefault();
				save( $( this ).closest( 'li' ) );
			} else if ( 'Escape' === event.key ) {
				$( this ).siblings( '.varconv-value-cancel' ).trigger( 'click' );
			}
		} );
} );
