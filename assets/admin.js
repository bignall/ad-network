/*
 * Ad Network: ad edit screen. Its sections are WP Foundation tabs (#adn-ad). On the Sizes tab,
 * each size of the ad is a card (its size, and an image or HTML); this script lists the cards on
 * the left, grouped by size, and shows the chosen one. It also keeps the tabs' badges up to date.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.adnAdmin || {};
	var frame = null;
	var target = null; // The card choosing an image.


	var i18n = cfg.i18n || {};

	// ----- The tabs ------------------------------------------------------------------------------

	function tabs() {
		return document.getElementById( 'adn-ad' );
	}

	// Fields added or removed fire no input event: have the tabs look again for unsaved changes.
	function tabsCheck() {
		var box = tabs();
		if ( box ) {
			box.dispatchEvent( new CustomEvent( 'wpf-tabs:check' ) );
		}
	}

	function badge( tab, text, attention ) {
		var el = document.getElementById( tab + '-tab' );
		if ( ! el ) {
			return;
		}
		var b = el.querySelector( '.wpf-tabs__badge' );
		if ( b ) {
			b.textContent = text;
		}
		if ( 'boolean' === typeof attention ) {
			el.classList.toggle( 'wpf-tabs__tab--attention', attention );
		}
	}

	// ----- Sizes: the list on the left -----------------------------------------------------------

	function info( $card ) {
		var key = $card.find( '.adn-size-key' ).val() || '';
		var type = $card.find( '.adn-size-type:checked' ).val() || 'image';
		var image = $card.find( '.adn-image-preview img' ).attr( 'src' ) || '';
		var hasImage = !! parseInt( $card.find( '.adn-image-id' ).val(), 10 );
		var html = $.trim( $card.find( 'textarea.adn-html' ).val() || '' );
		return {
			key: key,
			size: ( cfg.sizes || {} )[ key ] || null,
			type: type,
			image: 'image' === type && hasImage ? image : '',
			problem: ! key || ( 'image' === type ? ! hasImage : ! html ),
		};
	}

	function codeEditor( $card ) {
		var $area = $card.find( 'textarea.adn-html' );
		if ( ! $area.length || $area.data( 'adnEditor' ) || ! cfg.codeEditor || ! window.wp || ! wp.codeEditor ) {
			return $area.data( 'adnEditor' ) || null;
		}
		var editor = wp.codeEditor.initialize( $area[ 0 ], cfg.codeEditor );
		$area.data( 'adnEditor', editor );
		editor.codemirror.on( 'change', function ( cm ) {
			cm.save();
			$area.trigger( 'input' );
		} );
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

	// ----- HTML versions: a preview under the editor ------------------------------------------------

	var PREVIEW_HEAD = '<!doctype html><html><head><meta charset="utf-8"><style>html,body{margin:0;padding:0;background:transparent;overflow:hidden}html{pointer-events:none}</style></head><body>';

	// Shrinks the frame to fit the card while keeping the ad at its real size inside.
	function fitPreview( $card ) {
		var $wrap = $card.find( '.adn-html-preview' );
		var size = ( cfg.sizes || {} )[ $card.find( '.adn-size-key' ).val() ];
		if ( ! size || $wrap.prop( 'hidden' ) ) {
			return;
		}
		var room = $wrap.width();
		if ( ! room ) {
			return; // Not on screen yet: fitted when its card is shown.
		}
		var scale = Math.min( 1, room / size.width );
		$wrap.find( '.adn-html-preview__box' ).css( { width: Math.floor( size.width * scale ), height: Math.ceil( size.height * scale ) } );
		$wrap.find( '.adn-html-preview__frame' ).css( { width: size.width, height: size.height, transform: 1 === scale ? '' : 'scale(' + scale + ')' } );
		$wrap.find( '.adn-html-preview__dims' ).text(
			1 === scale ? size.width + '×' + size.height : cfg.i18n.previewDims.replace( '%1$s', size.width ).replace( '%2$s', size.height ).replace( '%3$s', Math.round( scale * 100 ) ).replace( '%%', '%' )
		);
	}

	function preview( $card ) {
		var $wrap = $card.find( '.adn-html-preview' );
		var type = $card.find( '.adn-size-type:checked' ).val() || 'image';
		var size = ( cfg.sizes || {} )[ $card.find( '.adn-size-key' ).val() ];
		var html = $.trim( $card.find( 'textarea.adn-html' ).val() || '' );
		if ( ! $wrap.length || 'html' !== type || ! size || ! html || ! window.wp || ! wp.apiFetch ) {
			$wrap.prop( 'hidden', true );
			return;
		}
		// Only the latest request for a card is shown.
		var ticket = ( $card.data( 'adnPreview' ) || 0 ) + 1;
		$card.data( 'adnPreview', ticket );
		wp.apiFetch( {
			path: '/adn/v1/preview',
			method: 'POST',
			data: { ad: parseInt( $( '#post_ID' ).val(), 10 ) || 0, html: html },
		} ).then( function ( out ) {
			if ( $card.data( 'adnPreview' ) !== ticket ) {
				return;
			}
			$wrap.find( '.adn-html-preview__frame' ).attr( 'srcdoc', PREVIEW_HEAD + ( out.html || '' ) + '</body></html>' );
			$wrap.find( '.adn-html-preview__note' ).prop( 'hidden', ! out.active );
			$wrap.prop( 'hidden', false );
			fitPreview( $card );
		} ).catch( function () {
			if ( $card.data( 'adnPreview' ) === ticket ) {
				$wrap.prop( 'hidden', true );
			}
		} );
	}

	function previewSoon( $card ) {
		clearTimeout( $card.data( 'adnPreviewTimer' ) );
		$card.data( 'adnPreviewTimer', setTimeout( function () {
			preview( $card );
		}, 400 ) );
	}

	function setUp( $card ) {
		toggleType( $card );
		checkImageSize( $card );
		preview( $card );
	}

	$( function () {
		var $list = $( '#adn-sizes' );
		if ( ! $list.length ) {
			return;
		}
		var $layout = $( '#adn-sizes-layout' );
		var $nav = $( '#adn-sizes-nav' );
		var current = null;

		function cards() {
			return $list.children( '.adn-size-card' );
		}

		function show( $card ) {
			if ( ! $card || ! $card.length ) {
				$card = cards().first();
			}
			current = $card[ 0 ];
			cards().removeClass( 'is-current' );
			$card.addClass( 'is-current' );
			$nav.find( '.adn-sizes-nav__item' ).each( function () {
				var on = $( this ).data( 'card' ) === current;
				$( this ).attr( 'aria-current', on ? 'true' : null );
			} );
			var editor = $card.find( 'textarea.adn-html' ).data( 'adnEditor' );
			if ( editor ) {
				editor.codemirror.refresh();
			}
			fitPreview( $card );
		}

		// Group the cards by size, in the order each size first appears.
		function buildNav() {
			var groups = [];
			var byKey = {};
			var problems = 0;
			cards().each( function () {
				var $card = $( this );
				var it = info( $card );
				if ( ! byKey[ it.key ] ) {
					byKey[ it.key ] = { key: it.key, size: it.size, items: [] };
					groups.push( byKey[ it.key ] );
				}
				byKey[ it.key ].items.push( { $card: $card, info: it } );
				problems += it.problem ? 1 : 0;
			} );

			$nav.empty();
			groups.forEach( function ( group ) {
				var $group = $( '<li class="adn-sizes-nav__group">' );
				var $head = $( '<div class="adn-sizes-nav__size">' ).text( group.size ? group.size.label : i18n.noSize );
				if ( group.size ) {
					$head.append( $( '<span class="adn-sizes-nav__dims">' ).text( group.size.width + '×' + group.size.height ) );
				}
				var $items = $( '<ul>' );
				group.items.forEach( function ( item, n ) {
					var it = item.info;
					var label = ( i18n.version || 'Version %d' ).replace( '%d', n + 1 );
					var $thumb = $( '<span class="adn-sizes-nav__thumb" aria-hidden="true">' );
					if ( it.image ) {
						$thumb.append( $( '<img alt="">' ).attr( 'src', it.image ) );
					} else {
						$thumb.addClass( 'adn-sizes-nav__thumb--' + it.type ).text( 'html' === it.type ? '</>' : '' );
					}
					var $button = $( '<button type="button" class="adn-sizes-nav__item">' )
						.append( $thumb )
						.append(
							$( '<span class="adn-sizes-nav__text">' )
								.append( $( '<span class="adn-sizes-nav__label">' ).text( label ) )
								.append( $( '<span class="adn-sizes-nav__type">' ).text( 'html' === it.type ? i18n.html : i18n.image ) )
						)
						.data( 'card', item.$card[ 0 ] );
					if ( it.problem ) {
						$button.addClass( 'adn-sizes-nav__item--problem' ).append(
							$( '<span class="adn-sizes-nav__problem" role="img">' ).attr( { 'aria-label': i18n.missing, title: i18n.missing } )
						);
					}
					$items.append( $( '<li>' ).append( $button ) );
					item.$card.find( '.adn-size-card__title' ).text( ( group.size ? group.size.label + ' · ' : '' ) + label );
				} );
				$nav.append( $group.append( $head ).append( $items ) );
			} );

			var count = cards().length;
			badge( 'adn-tab-sizes', count ? String( count ) : '', problems > 0 || ! count );
			show( current && $.contains( $list[ 0 ], current ) ? $( current ) : null );
		}

		var resizeTimer = null;
		$( window ).on( 'resize', function () {
			clearTimeout( resizeTimer );
			resizeTimer = setTimeout( function () {
				cards().each( function () {
					fitPreview( $( this ) );
				} );
			}, 150 );
		} );

		$nav.on( 'click', '.adn-sizes-nav__item', function () {
			show( $( $( this ).data( 'card' ) ) );
		} );

		cards().each( function () {
			setUp( $( this ) );
		} );
		$layout.addClass( 'adn-sizes-layout--ready' );
		buildNav();

		function addCard( key, type ) {
			var next = parseInt( $list.attr( 'data-next' ), 10 ) || 0;
			var html = $( '#adn-size-template' ).html().replace( /__i__/g, String( next ) );
			var $card = $( html );
			$list.attr( 'data-next', next + 1 ).append( $card );
			if ( key ) {
				$card.find( '.adn-size-key' ).val( key );
			}
			if ( type ) {
				$card.find( '.adn-size-type[value="' + type + '"]' ).prop( 'checked', true );
			}
			setUp( $card );
			current = $card[ 0 ];
			buildNav();
			tabsCheck();
			return $card;
		}

		$( '#adn-size-add' ).on( 'click', function () {
			addCard( '', '' ).find( '.adn-size-key' ).trigger( 'focus' );
		} );

		$list.on( 'click', '.adn-size-version', function () {
			var $from = $( this ).closest( '.adn-size-card' );
			var $card = addCard( $from.find( '.adn-size-key' ).val(), $from.find( '.adn-size-type:checked' ).val() );
			$card.find( '.adn-size-type:checked' ).trigger( 'focus' );
		} );

		var htmlTimer = null;
		$list.on( 'input', 'textarea.adn-html', function () {
			previewSoon( $( this ).closest( '.adn-size-card' ) );
			clearTimeout( htmlTimer );
			htmlTimer = setTimeout( buildNav, 300 );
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
				targetingBadge();
				tabsCheck();
			} );

			$chosen.on( 'click', '.adn-target-posts__remove', function () {
				$( this ).closest( 'li' ).remove();
				targetingBadge();
				tabsCheck();
			} );
		} );

		// Targeting is "on" once anything is chosen.
		function targetingBadge() {
			var $panel = $( '#adn-tab-targeting' );
			var on = $panel.find( 'input[name="adn[targeting][device]"]:checked' ).val() ||
				$panel.find( 'input[type="checkbox"][name^="adn[targeting]"]:checked' ).length ||
				$panel.find( '.adn-target-posts__chosen input' ).length;
			badge( 'adn-tab-targeting', on ? i18n.on : '' );
		}
		$( '#adn-tab-targeting' ).on( 'change', targetingBadge );

		// Rating.
		$( '#adn-tab-link' ).on( 'change', 'input[name="adn[rating]"]', function () {
			badge( 'adn-tab-link', ( i18n.stars || '%d★' ).replace( '%d', this.value ) );
		} );

		// Frequency caps.
		var $caps = $( '#adn-caps' );
		$( '#adn-cap-add' ).on( 'click', function () {
			var next = parseInt( $caps.attr( 'data-next' ), 10 ) || 0;
			var $row = $( $( '#adn-cap-template' ).html().replace( /__i__/g, String( next ) ) );
			$caps.attr( 'data-next', next + 1 ).append( $row );
			$row.find( 'input' ).trigger( 'focus' );
			capsChanged();
		} );
		$caps.on( 'click', '.adn-cap-remove', function () {
			$( this ).closest( '.adn-cap' ).remove();
			capsChanged();
		} );
		function capsChanged() {
			var count = $caps.children( '.adn-cap' ).length;
			badge( 'adn-tab-frequency', count ? String( count ) : '' );
			tabsCheck();
		}

		$list.on( 'click', '.adn-size-remove', function () {
			var $card = $( this ).closest( '.adn-size-card' );
			if ( 1 === $list.children( '.adn-size-card' ).length ) {
				window.alert( cfg.i18n.removeLast );
				return;
			}
			var $next = $card.next( '.adn-size-card' ).length ? $card.next( '.adn-size-card' ) : $card.prev( '.adn-size-card' );
			$card.remove();
			current = $next[ 0 ];
			buildNav();
			tabsCheck();
		} );

		$list.on( 'change', '.adn-size-type', function () {
			toggleType( $( this ).closest( '.adn-size-card' ) );
			preview( $( this ).closest( '.adn-size-card' ) );
			buildNav();
		} );

		$list.on( 'change', '.adn-size-key', function () {
			checkImageSize( $( this ).closest( '.adn-size-card' ) );
			preview( $( this ).closest( '.adn-size-card' ) );
			buildNav();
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
					$card.find( '.adn-image-id' ).trigger( 'change' );
					buildNav();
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
			$card.find( '.adn-image-id' ).trigger( 'change' );
			buildNav();
		} );
	} );
}( jQuery ) );
