/**
 * Ad Network loader.
 *
 * Pages are cached, so slots arrive empty. This script asks the server which ad goes in each
 * slot (one request per page), drops the ads in, and reports views (at least half the ad on
 * screen for one second) and clicks back using the signed token that came with each ad.
 *
 * Frequency caps: for ads that have them, views are also remembered in this browser
 * (localStorage "adnSeen": ad ID => how long to keep them, and [time, size, version] per view)
 * and sent with each request as ages in seconds, so the server can leave out ads seen enough.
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

	var SEEN_KEY = 'adnSeen';
	var SEEN_MAX = 100; // Views kept per ad (the highest cap).

	function readSeen() {
		try {
			var seen = JSON.parse( window.localStorage.getItem( SEEN_KEY ) || '{}' );
			return seen && 'object' === typeof seen ? seen : {};
		} catch ( e ) {
			return {}; // Storage blocked or garbled: no caps for this visitor.
		}
	}

	/** Drop views older than each ad's longest cap period. */
	function pruneSeen( seen ) {
		var now = Date.now();
		Object.keys( seen ).forEach( function ( id ) {
			var entry = seen[ id ];
			var keep = entry && Array.isArray( entry.v ) ? entry.v.filter( function ( view ) {
				return Array.isArray( view ) && now - view[ 0 ] < ( entry.w || 0 ) * 1000;
			} ) : [];
			if ( keep.length ) {
				entry.v = keep.slice( -SEEN_MAX );
			} else {
				delete seen[ id ];
			}
		} );
		return seen;
	}

	function rememberView( slot ) {
		var seen = pruneSeen( readSeen() );
		var id = slot.getAttribute( 'data-adn-ad' );
		var entry = seen[ id ] || { w: 0, v: [] };
		entry.w = slot.adnCap;
		entry.v.push( [ Date.now(), slot.adnSize || '', slot.adnVersion || '' ] );
		entry.v = entry.v.slice( -SEEN_MAX );
		seen[ id ] = entry;
		try {
			window.localStorage.setItem( SEEN_KEY, JSON.stringify( seen ) );
		} catch ( e ) {}
	}

	/** The views to send: ad ID => [age in seconds, size, version]. */
	function seenForRequest() {
		var seen = pruneSeen( readSeen() );
		var now = Date.now();
		var out = {};
		Object.keys( seen ).forEach( function ( id ) {
			out[ id ] = seen[ id ].v.map( function ( view ) {
				return [ Math.max( 0, Math.round( ( now - view[ 0 ] ) / 1000 ) ), view[ 1 ], view[ 2 ] ];
			} );
		} );
		return out;
	}

	/** A view: counted for the stats (with a token) and for the ad's caps. */
	function viewed( slot ) {
		report( slot.adnToken, 'view' );
		if ( slot.adnCap ) {
			rememberView( slot );
		}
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
			viewed( slot );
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
									viewed( el );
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
		slot.adnCap = parseInt( ad.cap, 10 ) || 0;
		slot.adnSize = ad.size || '';
		slot.adnVersion = ad.version || '';
		slot.setAttribute( 'data-adn-ad', String( ad.ad ) );
		slot.classList.add( 'adn-slot--filled' );
		if ( ad.token || slot.adnCap ) {
			watchViews( slot );
		}
		if ( ad.token ) {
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

		return post( '/serve', { page: config.pageId || 0, slots: request, exclude: shown, seen: seenForRequest() }, true )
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
