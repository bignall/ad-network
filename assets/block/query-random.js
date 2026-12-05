/**
 * "Random pick" panel for the Query Loop block. Stores the chosen content source in the block's
 * query settings (query.adnRandom); Ad Network turns it into the loop's adn_random argument when
 * the page is built. No build step: uses the wp.* globals.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var ToggleControl = wp.components.ToggleControl;
	var SelectControl = wp.components.SelectControl;
	var Notice = wp.components.Notice;
	var ExternalLink = wp.components.ExternalLink;
	var cfg = window.adnQueryRandom || { sources: [], settings: '' };
	var DEFAULT = 'adn/posts';

	function panel( props ) {
		var query = props.attributes.query || {};
		var choice = query.adnRandom || '';
		var on = '' !== choice;

		function setChoice( value ) {
			var next = Object.assign( {}, query );
			if ( value ) {
				next.adnRandom = value;
			} else {
				delete next.adnRandom;
			}
			props.setAttributes( { query: next } );
		}

		var known = cfg.sources.some( function ( s ) {
			return s.value === choice;
		} );

		return el(
			PanelBody,
			{ title: __( 'Random pick (Ad Network)', 'ad-network' ), initialOpen: on },
			el( ToggleControl, {
				label: __( 'Show a random pick', 'ad-network' ),
				checked: on,
				onChange: function ( value ) { setChoice( value ? DEFAULT : '' ); },
				help: __( 'Each time the page is shown, picks posts at random from the ones this loop finds, with newer posts more likely. The editor preview still shows the newest.', 'ad-network' ),
				__nextHasNoMarginBottom: true,
			} ),
			on ? el( SelectControl, {
				label: __( 'Content source', 'ad-network' ),
				value: known ? choice : DEFAULT,
				options: cfg.sources,
				onChange: setChoice,
				help: __( 'Sets how many of the newest posts to pick from, how strongly to favour new ones and the order. The loop\'s own filters and number of items still apply.', 'ad-network' ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ) : null,
			on && query.inherit
				? el( Notice, { status: 'warning', isDismissible: false }, __( 'This loop uses the page\'s own query (archive or search pages), so it isn\'t randomised. Turn off "Default query" (Query type) to use a random pick.', 'ad-network' ) )
				: null,
			on && ! known
				? el( Notice, { status: 'warning', isDismissible: false }, __( 'The chosen source no longer exists, so Random posts is used.', 'ad-network' ) )
				: null,
			on && cfg.settings
				? el( 'p', null, el( ExternalLink, { href: cfg.settings }, __( 'Content source settings', 'ad-network' ) ) )
				: null
		);
	}

	var withRandomPick = wp.compose.createHigherOrderComponent( function ( BlockEdit ) {
		return function ( props ) {
			if ( 'core/query' !== props.name ) {
				return el( BlockEdit, props );
			}
			return el(
				Fragment,
				null,
				el( BlockEdit, props ),
				el( InspectorControls, null, panel( props ) )
			);
		};
	}, 'withAdnRandomPick' );

	wp.hooks.addFilter( 'editor.BlockEdit', 'ad-network/query-random-pick', withRandomPick );
}( window.wp ) );
