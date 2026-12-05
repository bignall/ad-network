/**
 * Ad Network loader.
 *
 * Pages are cached, so slots arrive empty. This script asks the server which ad goes in each
 * slot (one request per page), drops the ads in, and reports views (at least half the ad on
 * screen for one second) and clicks back using the signed token that came with each ad.
 */
( function () {
	'use strict';

	var config = window.adnConfig || {};
	if ( ! config.endpoint || ! window.fetch ) {
		return;
	}

	var VIEW_RATIO = 0.5;
	var VIEW_MS = 1000;
	var counter = 0;
	var observer = null;

	function isMobile() {
		return window.innerWidth < ( config.breakpoint || 768 );
	}

	function post( path, body, useNonce ) {
		var headers = { 'Content-Type': 'application/json' };
		if ( useNonce && config.nonce ) {
			headers[ 'X-WP-Nonce' ] = config.nonce;
		}
		return fetch( config.endpoint + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers,
			body: JSON.stringify( body ),
		} ).then( function ( res ) {
			// An expired nonce makes WordPress refuse the request; ask again anonymously.
			if ( 403 === res.status && useNonce && config.nonce ) {
				return post( path, body, false );
			}
			return res.ok ? res.json() : { ads: {} };
		} );
	}

	function report( token, event ) {
		if ( ! token ) {
			return;
		}
		var url = config.endpoint + '/event';
		var data = new URLSearchParams( { t: token, e: event } );
		if ( navigator.sendBeacon && navigator.sendBeacon( url, data ) ) {
			return;
		}
		fetch( url, { method: 'POST', body: data, keepalive: true, credentials: 'same-origin' } ).catch( function () {} );
	}

	/** innerHTML never runs <script> tags; recreate them so third-party ad code works. */
	function runScripts( container ) {
		var scripts = container.querySelectorAll( 'script' );
		Array.prototype.forEach.call( scripts, function ( old ) {
			var fresh = document.createElement( 'script' );
			Array.prototype.forEach.call( old.attributes, function ( attr ) {
				fresh.setAttribute( attr.name, attr.value );
			} );
			fresh.text = old.text;
			old.parentNode.replaceChild( fresh, old );
		} );
	}

	function watchViews( slot ) {
		if ( ! ( 'IntersectionObserver' in window ) ) {
			report( slot.adnToken, 'view' );
			return;
		}
		if ( ! observer ) {
			observer = new IntersectionObserver( function ( entries ) {
				entries.forEach( function ( entry ) {
					var el = entry.target;
					if ( entry.isIntersecting && entry.intersectionRatio >= VIEW_RATIO ) {
						if ( ! el.adnTimer ) {
							el.adnTimer = setTimeout( function () {
								if ( 'visible' === document.visibilityState ) {
									observer.unobserve( el );
									report( el.adnToken, 'view' );
								}
								el.adnTimer = null;
							}, VIEW_MS );
						}
					} else if ( el.adnTimer ) {
						clearTimeout( el.adnTimer );
						el.adnTimer = null;
					}
				} );
			}, { threshold: [ 0, VIEW_RATIO ] } );
		}
		observer.observe( slot );
	}

	function watchClicks( slot ) {
		var onClick = function ( event ) {
			if ( 'auxclick' === event.type && 1 !== event.button ) {
				return;
			}
			if ( event.target.closest && event.target.closest( 'a[href]' ) ) {
				report( slot.adnToken, 'click' );
			}
		};
		slot.addEventListener( 'click', onClick );
		slot.addEventListener( 'auxclick', onClick );
	}

	function fill( slot, ad ) {
		var box = slot.querySelector( '.adn-slot__ad' ) || slot;
		box.innerHTML = ad.html;
		if ( ad.thirdParty ) {
			runScripts( box );
		}
		slot.adnToken = ad.token;
		slot.setAttribute( 'data-adn-ad', String( ad.ad ) );
		slot.classList.add( 'adn-slot--filled' );
		if ( ad.token ) {
			watchViews( slot );
			watchClicks( slot );
		}
	}

	/** Source lists rendered on the server less than this long ago are fresh, not from a cache. */
	var FRESH_SECONDS = 60;

	/** Whether a source spot's list came from a page cache and needs picking again. */
	function stale( slot ) {
		var rendered = parseInt( slot.getAttribute( 'data-adn-rendered' ), 10 );
		// A badly set clock just means a fresh page gets picked again; that's harmless.
		return ! rendered || Math.abs( Date.now() / 1000 - rendered ) > FRESH_SECONDS;
	}

	function fillSource( slot, item ) {
		var box = slot.querySelector( '.adn-slot__ad' ) || slot;
		box.innerHTML = item.html;
		slot.classList.add( 'adn-slot--filled' );
		slot.dispatchEvent( new CustomEvent( 'adn:filled', { bubbles: true, detail: { source: item.source } } ) );
	}

	function load( root ) {
		var mobile = isMobile();
		var slots = ( root || document ).querySelectorAll( '.adn-slot:not([data-adn-id])' );
		var request = [];
		var byId = {};
		var refreshing = [];

		// Source lists picked again replace their ad spots too: fill those once the new list is in.
		Array.prototype.forEach.call( slots, function ( slot ) {
			if ( slot.hasAttribute( 'data-adn-source' ) && stale( slot ) ) {
				refreshing.push( slot );
			}
		} );

		Array.prototype.forEach.call( slots, function ( slot ) {
			if ( ! slot.hasAttribute( 'data-adn-source' ) && refreshing.some( function ( list ) {
				return list.contains( slot );
			} ) ) {
				return;
			}
			var id = 's' + ( ++counter );
			slot.setAttribute( 'data-adn-id', id );
			var source = slot.getAttribute( 'data-adn-source' );
			if ( source ) {
				if ( refreshing.indexOf( slot ) >= 0 ) {
					var args = {};
					try {
						args = JSON.parse( slot.getAttribute( 'data-adn-args' ) || '{}' );
					} catch ( e ) {}
					byId[ id ] = slot;
					request.push( { id: id, source: source, count: parseInt( slot.getAttribute( 'data-adn-count' ), 10 ) || 6, args: args } );
				}
				return;
			}
			var size = slot.getAttribute( mobile ? 'data-adn-mobile' : 'data-adn-desktop' );
			if ( ! size ) {
				return; // Hidden at this screen size.
			}
			byId[ id ] = slot;
			request.push( {
				id: id,
				size: size,
				category: slot.getAttribute( 'data-adn-category' ) || '',
				placement: slot.getAttribute( 'data-adn-placement' ) || '',
			} );
		} );

		if ( ! request.length ) {
			return Promise.resolve();
		}

		// Ads already on the page, so a later request doesn't repeat them.
		var shown = Array.prototype.map.call( document.querySelectorAll( '.adn-slot[data-adn-ad]' ), function ( slot ) {
			return parseInt( slot.getAttribute( 'data-adn-ad' ), 10 ) || 0;
		} ).filter( Boolean );

		return post( '/serve', { page: config.pageId || 0, slots: request, exclude: shown }, true )
			.then( function ( data ) {
				var ads = ( data && data.ads ) || {};
				var lists = [];
				Object.keys( byId ).forEach( function ( id ) {
					if ( byId[ id ].hasAttribute( 'data-adn-source' ) ) {
						// Keep the list from the page if the fresh pick didn't come back.
						if ( ads[ id ] && ads[ id ].html ) {
							fillSource( byId[ id ], ads[ id ] );
						}
						lists.push( byId[ id ] );
					} else if ( ads[ id ] ) {
						fill( byId[ id ], ads[ id ] );
					} else {
						byId[ id ].classList.add( 'adn-slot--empty' );
					}
				} );
				// Ad spots inside the lists (new, or kept when the fresh pick failed).
				return lists.length ? Promise.all( lists.map( function ( list ) {
					return load( list );
				} ) ) : null;
			} )
			.catch( function () {
				Object.keys( byId ).forEach( function ( id ) {
					if ( ! byId[ id ].hasAttribute( 'data-adn-source' ) ) {
						byId[ id ].classList.add( 'adn-slot--empty' );
					}
				} );
			} );
	}

	// Let themes and builders load slots they add after the page has loaded.
	window.adnLoad = load;

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			load();
		} );
	} else {
		load();
	}
}() );
