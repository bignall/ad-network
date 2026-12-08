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
 *
 * Sticky bar and popup ([data-adn-float]): shown once their slot has an ad. The popup's slot is
 * only asked for when it opens (after a delay or a scroll depth). Closing one keeps it closed for
 * the placement's "stays closed for": this page, the visit (sessionStorage) or a day or week
 * (localStorage "adnClosed": placement => until).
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
		report( slot.adnToken, 'view', slot.adnEndpoint );
		if ( slot.adnCap ) {
			rememberView( slot );
		}
	}

	/** Views and clicks go to whoever served the ad: this site, or a remote ad server. */
	function report( token, event, endpoint ) {
		if ( ! token ) {
			return;
		}
		var url = ( endpoint || config.endpoint ) + '/event';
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
				report( slot.adnToken, 'click', slot.adnEndpoint );
			}
		};
		slot.addEventListener( 'click', onClick );
		slot.addEventListener( 'auxclick', onClick );
	}

	/* Sticky bar and popup. */

	var CLOSED_KEY = 'adnClosed';
	var CLOSED_DAYS = { day: 1, week: 7 };
	var lastFocus = null;

	function storageGet( store, key ) {
		try {
			var value = JSON.parse( window[ store ].getItem( key ) || '{}' );
			return value && 'object' === typeof value ? value : {};
		} catch ( e ) {
			return {};
		}
	}

	function storageSet( store, key, value ) {
		try {
			window[ store ].setItem( key, JSON.stringify( value ) );
		} catch ( e ) {}
	}

	function isClosed( name ) {
		if ( storageGet( 'sessionStorage', CLOSED_KEY )[ name ] ) {
			return true;
		}
		return ( storageGet( 'localStorage', CLOSED_KEY )[ name ] || 0 ) > Date.now();
	}

	function rememberClosed( name, closedFor ) {
		if ( 'visit' === closedFor ) {
			var visit = storageGet( 'sessionStorage', CLOSED_KEY );
			visit[ name ] = 1;
			storageSet( 'sessionStorage', CLOSED_KEY, visit );
		} else if ( CLOSED_DAYS[ closedFor ] ) {
			var until = storageGet( 'localStorage', CLOSED_KEY );
			var now = Date.now();
			Object.keys( until ).forEach( function ( key ) {
				if ( until[ key ] <= now ) {
					delete until[ key ];
				}
			} );
			until[ name ] = now + CLOSED_DAYS[ closedFor ] * 86400000;
			storageSet( 'localStorage', CLOSED_KEY, until );
		}
	}

	/** Make room for a sticky bar so it doesn't cover the top or bottom of the page. */
	function padFor( float, on ) {
		var side = float.classList.contains( 'adn-float--top' ) ? 'paddingTop' : 'paddingBottom';
		var body = document.body;
		if ( on ) {
			float.adnPadding = body.style[ side ];
			var current = parseFloat( window.getComputedStyle( body )[ side ] ) || 0;
			body.style[ side ] = ( current + float.offsetHeight ) + 'px';
		} else if ( undefined !== float.adnPadding ) {
			body.style[ side ] = float.adnPadding;
		}
	}

	function showFloat( float ) {
		float.hidden = false;
		if ( 'popup' === float.getAttribute( 'data-adn-float' ) ) {
			lastFocus = document.activeElement;
			var close = float.querySelector( '[data-adn-close]' );
			if ( close ) {
				close.focus();
			}
		} else {
			padFor( float, true );
		}
	}

	function closeFloat( float ) {
		if ( float.hidden && float.parentNode ) {
			float.parentNode.removeChild( float );
			return;
		}
		rememberClosed( float.getAttribute( 'data-adn-float' ), float.getAttribute( 'data-adn-closed-for' ) );
		if ( 'popup' === float.getAttribute( 'data-adn-float' ) ) {
			if ( lastFocus && lastFocus.focus ) {
				lastFocus.focus();
			}
		} else {
			padFor( float, false );
		}
		if ( float.parentNode ) {
			float.parentNode.removeChild( float );
		}
	}

	function openPopup( popup ) {
		if ( popup.adnOpening ) {
			return;
		}
		popup.adnOpening = true;
		load( popup ).then( function () {
			if ( popup.querySelector( '.adn-slot--filled' ) ) {
				showFloat( popup );
			} else if ( popup.parentNode ) {
				popup.parentNode.removeChild( popup );
			}
		} );
	}

	/** How far down the page the visitor is, 0–100 (a page too short to scroll counts as 100). */
	function scrolled() {
		var room = document.documentElement.scrollHeight - window.innerHeight;
		return room <= 0 ? 100 : Math.min( 100, ( window.scrollY / room ) * 100 );
	}

	function setUpFloats() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-adn-float]' ), function ( float ) {
			var name = float.getAttribute( 'data-adn-float' );
			if ( isClosed( name ) ) {
				float.parentNode.removeChild( float );
				return;
			}
			float.addEventListener( 'click', function ( event ) {
				// The close button, or the dimmed page around a popup.
				if ( event.target.closest( '[data-adn-close]' ) || ( 'popup' === name && event.target === float ) ) {
					closeFloat( float );
				}
			} );
			if ( 'popup' !== name ) {
				return;
			}
			if ( 'scroll' === float.getAttribute( 'data-adn-trigger' ) ) {
				var depth = parseInt( float.getAttribute( 'data-adn-scroll' ), 10 ) || 50;
				var onScroll = function () {
					if ( scrolled() >= depth ) {
						window.removeEventListener( 'scroll', onScroll );
						openPopup( float );
					}
				};
				window.addEventListener( 'scroll', onScroll, { passive: true } );
				onScroll();
			} else {
				setTimeout( function () {
					openPopup( float );
				}, ( parseInt( float.getAttribute( 'data-adn-delay' ), 10 ) || 0 ) * 1000 );
			}
		} );
		document.addEventListener( 'keydown', function ( event ) {
			var popup = document.querySelector( '[data-adn-float="popup"]:not([hidden])' );
			if ( 'Escape' === event.key && popup ) {
				closeFloat( popup );
			}
		} );
	}

	function fill( slot, ad ) {
		var box = slot.querySelector( '.adn-slot__ad' ) || slot;
		box.innerHTML = ad.html;
		if ( ad.thirdParty ) {
			runScripts( box );
		}
		slot.adnToken = ad.token;
		slot.adnEndpoint = ad.endpoint || '';
		if ( ad.endpoint ) {
			slot.setAttribute( 'data-adn-remote', '' );
		}
		slot.adnCap = parseInt( ad.cap, 10 ) || 0;
		slot.adnSize = ad.size || '';
		slot.adnVersion = ad.version || '';
		slot.setAttribute( 'data-adn-ad', String( ad.ad ) );
		slot.classList.add( 'adn-slot--filled' );
		var float = slot.closest( '[data-adn-float="sticky"]' );
		if ( float ) {
			showFloat( float );
		}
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
			// The popup's slot waits until the popup opens.
			var lazy = slot.closest( '[data-adn-lazy]' );
			if ( lazy && ! ( root && ( root === lazy || lazy.contains( root ) ) ) ) {
				return;
			}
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

		// Ads already on the page, so a later request doesn't repeat them: this site's and the
		// remote server's are numbered apart.
		function shownAds( fromRemote ) {
			return Array.prototype.filter.call( document.querySelectorAll( '.adn-slot[data-adn-ad]' ), function ( slot ) {
				return slot.hasAttribute( 'data-adn-remote' ) === fromRemote;
			} ).map( function ( slot ) {
				return parseInt( slot.getAttribute( 'data-adn-ad' ), 10 ) || 0;
			} ).filter( Boolean );
		}

		var device = mobile ? 'mobile' : 'desktop';
		// A remote ad server (an add-on adds it with the adn_frontend_config filter): its `url` takes
		// the same spots, `params` go along with every request, and `mix` is the share of spots it
		// is asked first.
		var remote = config.remote && config.remote.url ? config.remote : null;

		function askHere( list ) {
			return list.length ? post( '/serve', { page: config.pageId || 0, slots: list, exclude: shownAds( false ), seen: seenForRequest(), context: config.context || {}, device: device }, true ) : Promise.resolve( { ads: {} } );
		}

		function remoteBody( body ) {
			var params = remote.params || {};
			Object.keys( params ).forEach( function ( key ) {
				if ( ! ( key in body ) ) {
					body[ key ] = params[ key ];
				}
			} );
			return body;
		}

		// The remote server answers spots by size only: its categories aren't this site's.
		function askRemote( list ) {
			if ( ! remote || ! list.length ) {
				return Promise.resolve( { ads: {} } );
			}
			return fetch( remote.url, {
				method: 'POST',
				credentials: 'omit',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( remoteBody( {
					slots: list.map( function ( item ) {
						return { id: item.id, size: item.size };
					} ),
					exclude: shownAds( true ),
					seen: seenForRequest(),
					device: device,
				} ) ),
			} ).then( function ( res ) {
				return res.ok ? res.json() : { ads: {} };
			} ).catch( function () {
				return { ads: {} };
			} );
		}

		// A share of ad spots asks the remote server first; the rest ask this site. Either way, a spot
		// left empty asks the other one.
		var mix = remote ? Math.max( 0, Math.min( 100, parseInt( remote.mix, 10 ) || 0 ) ) : 0;
		var here = [];
		var there = [];
		request.forEach( function ( item ) {
			( ! item.source && mix && Math.random() * 100 < mix ? there : here ).push( item );
		} );

		function merge( into, data ) {
			var ads = ( data && data.ads ) || {};
			Object.keys( ads ).forEach( function ( id ) {
				into[ id ] = ads[ id ];
			} );
			return into;
		}

		function missing( list, ads ) {
			return list.filter( function ( item ) {
				return ! item.source && ! ads[ item.id ];
			} );
		}

		return Promise.all( [ askHere( here ), askRemote( there ) ] )
			.then( function ( answers ) {
				var ads = merge( merge( {}, answers[ 0 ] ), answers[ 1 ] );
				return Promise.all( [ askRemote( missing( here, ads ) ), askHere( missing( there, ads ) ) ] ).then( function ( more ) {
					return merge( merge( ads, more[ 0 ] ), more[ 1 ] );
				} );
			} )
			.then( function ( ads ) {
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
						// A sticky bar with no ad stays away.
						var empty = byId[ id ].closest( '[data-adn-float="sticky"]' );
						if ( empty && empty.parentNode ) {
							empty.parentNode.removeChild( empty );
						}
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

	function start() {
		setUpFloats();
		load();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
