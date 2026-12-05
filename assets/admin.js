/* Ad Network: ad edit screen. Each size of the ad is a card: its size, and an image or HTML. */
( function ( $ ) {
	'use strict';

	var cfg = window.adnAdmin || {};
	var frame = null;
	var target = null; // The card choosing an image.

	function codeEditor( $card ) {
		var $area = $card.find( 'textarea.adn-html' );
		if ( ! $area.length || $area.data( 'adnEditor' ) || ! cfg.codeEditor || ! window.wp || ! wp.codeEditor ) {
			return $area.data( 'adnEditor' ) || null;
		}
		var editor = wp.codeEditor.initialize( $area[ 0 ], cfg.codeEditor );
		$area.data( 'adnEditor', editor );
		return editor;
	}

	function toggleType( $card ) {
		var type = $card.find( '.adn-size-type:checked' ).val() || 'image';
		$card.find( '.adn-type-image' ).toggle( 'image' === type );
		$card.find( '.adn-type-html' ).toggle( 'html' === type );
		if ( 'html' === type ) {
			var editor = codeEditor( $card );
			if ( editor ) {
				editor.codemirror.refresh();
			}
		}
	}

	function checkImageSize( $card ) {
		var $warn = $card.find( '.adn-image-warning' );
		var w = parseInt( $warn.attr( 'data-width' ), 10 );
		var h = parseInt( $warn.attr( 'data-height' ), 10 );
		var size = ( cfg.sizes || {} )[ $card.find( '.adn-size-key' ).val() ];
		if ( ! w || ! h || ! size || ( w === size.width && h === size.height ) || ( w * size.height === h * size.width ) ) {
			$warn.text( '' ).hide();
			return;
		}
		$warn.text( cfg.i18n.mismatch.replace( '%1$s', w ).replace( '%2$s', h ).replace( '%3$s', size.width ).replace( '%4$s', size.height ) ).show();
	}

	function setUp( $card ) {
		toggleType( $card );
		checkImageSize( $card );
	}

	$( function () {
		var $list = $( '#adn-sizes' );
		if ( ! $list.length ) {
			return;
		}
		$list.children( '.adn-size-card' ).each( function () {
			setUp( $( this ) );
		} );

		$( '#adn-size-add' ).on( 'click', function () {
			var next = parseInt( $list.attr( 'data-next' ), 10 ) || 0;
			var html = $( '#adn-size-template' ).html().replace( /__i__/g, String( next ) );
			var $card = $( html );
			$list.attr( 'data-next', next + 1 ).append( $card );
			setUp( $card );
				$card.find( '.adn-size-key' ).trigger( 'focus' );
		} );

		// Frequency caps.
		var $caps = $( '#adn-caps' );
		$( '#adn-cap-add' ).on( 'click', function () {
			var next = parseInt( $caps.attr( 'data-next' ), 10 ) || 0;
			var $row = $( $( '#adn-cap-template' ).html().replace( /__i__/g, String( next ) ) );
			$caps.attr( 'data-next', next + 1 ).append( $row );
			$row.find( 'input' ).trigger( 'focus' );
		} );
		$caps.on( 'click', '.adn-cap-remove', function () {
			$( this ).closest( '.adn-cap' ).remove();
		} );

		$list.on( 'click', '.adn-size-remove', function () {
			var $card = $( this ).closest( '.adn-size-card' );
			if ( 1 === $list.children( '.adn-size-card' ).length ) {
				window.alert( cfg.i18n.removeLast );
				return;
			}
			$card.remove();
			} );

		$list.on( 'change', '.adn-size-type', function () {
			toggleType( $( this ).closest( '.adn-size-card' ) );
		} );

		$list.on( 'change', '.adn-size-key', function () {
			checkImageSize( $( this ).closest( '.adn-size-card' ) );
			} );

		$list.on( 'click', '.adn-image-choose', function ( e ) {
			e.preventDefault();
			target = $( this ).closest( '.adn-size-card' );
			if ( ! frame ) {
				frame = wp.media( {
					title: cfg.i18n.chooseImage,
					button: { text: cfg.i18n.useImage },
					library: { type: 'image' },
					multiple: false,
				} );
				frame.on( 'select', function () {
					var img = frame.state().get( 'selection' ).first().toJSON();
					var $card = target;
					$card.find( '.adn-image-id' ).val( img.id );
					$card.find( '.adn-image-preview' ).empty().append( $( '<img>' ).attr( { src: img.url, alt: '' } ) );
					$card.find( '.adn-image-warning' ).attr( { 'data-width': img.width, 'data-height': img.height } );
					if ( ! $card.find( '.adn-alt' ).val() && img.alt ) {
						$card.find( '.adn-alt' ).val( img.alt );
					}
					$card.find( '.adn-image-remove' ).prop( 'hidden', false );
					// Picking an image of a known size fills in a blank size.
					var $key = $card.find( '.adn-size-key' );
					if ( ! $key.val() ) {
						$.each( cfg.sizes || {}, function ( key, size ) {
							var $opt = $key.find( 'option[value="' + key + '"]' );
							if ( size.width === img.width && size.height === img.height && $opt.length ) {
								$key.val( key );
														return false;
							}
						} );
					}
					checkImageSize( $card );
				} );
			}
			frame.open();
		} );

		$list.on( 'click', '.adn-image-remove', function ( e ) {
			e.preventDefault();
			var $card = $( this ).closest( '.adn-size-card' );
			$card.find( '.adn-image-id' ).val( '' );
			$card.find( '.adn-image-preview' ).empty();
			$card.find( '.adn-image-warning' ).attr( { 'data-width': '', 'data-height': '' } );
			$( this ).prop( 'hidden', true );
			checkImageSize( $card );
		} );
	} );
}( jQuery ) );
