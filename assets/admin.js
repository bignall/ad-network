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

		// Targeting: find posts and pages to add.
		var searchTimer = null;
		$( '.adn-target-posts' ).each( function () {
			var $box = $( this );
			var $results = $box.find( '.adn-target-posts__results' );
			var $chosen = $box.find( '.adn-target-posts__chosen' );
			var name = $box.attr( 'data-name' );

			function has( id ) {
				return $chosen.find( 'input[value="' + id + '"]' ).length > 0;
			}

			$box.find( '.adn-target-posts__search' ).on( 'input', function () {
				var term = $.trim( this.value );
				clearTimeout( searchTimer );
				if ( term.length < 2 || ! window.wp || ! wp.apiFetch ) {
					$results.empty();
					return;
				}
				searchTimer = setTimeout( function () {
					wp.apiFetch( { path: '/wp/v2/search?type=post&per_page=10&search=' + encodeURIComponent( term ) } ).then( function ( items ) {
						$results.empty();
						items = ( items || [] ).filter( function ( item ) {
							return 'adn_ad' !== item.subtype && ! has( item.id );
						} );
						if ( ! items.length ) {
							$results.append( $( '<li class="description">' ).text( cfg.i18n.noResults ) );
						}
						items.forEach( function ( item ) {
							var label = $( '<div>' ).html( item.title || ( '#' + item.id ) ).text() + ' (' + item.subtype + ')';
							$results.append( $( '<li>' ).append( $( '<button type="button" class="button-link">' ).text( label ).attr( 'data-id', item.id ).attr( 'data-title', label ) ) );
						} );
					} ).catch( function () {
						$results.empty();
					} );
				}, 250 );
			} );

			$results.on( 'click', 'button', function () {
				var id = $( this ).attr( 'data-id' );
				if ( ! has( id ) ) {
					$chosen.append(
						$( '<li>' )
							.append( $( '<input type="hidden">' ).attr( 'name', name ).val( id ) )
							.append( document.createTextNode( $( this ).attr( 'data-title' ) + ' ' ) )
							.append( $( '<button type="button" class="button-link button-link-delete adn-target-posts__remove">' ).text( cfg.i18n.remove ) )
					);
				}
				$( this ).closest( 'li' ).remove();
			} );

			$chosen.on( 'click', '.adn-target-posts__remove', function () {
				$( this ).closest( 'li' ).remove();
			} );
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
