/**
 * Ad Spot block (editor). Rendered on the server, so the editor shows a labelled placeholder
 * with the spot's settings instead of a live ad or list. No build step: uses the wp.* globals.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var Notice = wp.components.Notice;
	var RangeControl = wp.components.RangeControl;
	var cfg = window.adnBlock || { placements: [], categories: [], sizes: [], sources: [], looks: [], maxCount: 50 };
	cfg.sources = cfg.sources || [];
	cfg.looks = cfg.looks || [];

	var showOptions = [
		{ value: 'ads', label: __( 'Ads', 'ad-network' ) },
		{ value: 'source', label: __( 'A content source (posts, comments...)', 'ad-network' ) },
	];

	function showControl( a, set ) {
		return el( SelectControl, {
			label: __( 'Show', 'ad-network' ),
			value: a.show || 'ads',
			options: showOptions,
			onChange: function ( v ) { set( { show: v } ); },
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
		} );
	}

	function editSource( props ) {
		var a = props.attributes;
		var set = props.setAttributes;
		var source = null;
		cfg.sources.forEach( function ( s ) {
			if ( s.value === a.source ) {
				source = s;
			}
		} );
		var sourceOptions = [ { value: '', label: __( 'Choose a source', 'ad-network' ) } ].concat( cfg.sources );
		var summary = ! a.source
			? __( 'Choose a content source in the block settings.', 'ad-network' )
			: sprintf(
				/* translators: 1: source name, 2: number of items, 3: look */
				__( '%1$s · %2$d items · %3$s', 'ad-network' ),
				source ? source.label : a.source,
				a.count || 3,
				source && source.looks ? label( cfg.looks, a.look, a.look ) : __( 'its own look', 'ad-network' )
			);

		return el(
			'div',
			useBlockProps( { className: 'adn-block-placeholder' + ( a.source ? '' : ' is-incomplete' ) } ),
			el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Ad spot', 'ad-network' ) },
					showControl( a, set ),
					el( SelectControl, {
						label: __( 'Content source', 'ad-network' ),
						value: a.source,
						options: sourceOptions,
						onChange: function ( v ) { set( { source: v } ); },
						help: __( 'Make your own under Ads → Settings → Content sources, and set there how each one picks.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					a.source && ! source
						? el( Notice, { status: 'warning', isDismissible: false }, __( 'This source no longer exists, so the spot shows nothing.', 'ad-network' ) )
						: null,
					el( RangeControl, {
						label: __( 'How many', 'ad-network' ),
						value: a.count || 3,
						min: 1,
						max: cfg.maxCount || 50,
						onChange: function ( v ) { set( { count: v || 3 } ); },
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					source && ! source.looks ? null : el( SelectControl, {
						label: __( 'Look', 'ad-network' ),
						value: a.look,
						options: cfg.looks,
						onChange: function ( v ) { set( { look: v } ); },
						help: source ? null : __( 'For your own sources and Random posts. Sources from other plugins have their own look.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} )
				),
				el(
					PanelBody,
					{ title: __( 'Ads in the list', 'ad-network' ), initialOpen: 'source' !== ( a.ads || 'source' ) },
					el( SelectControl, {
						label: __( 'Mix in ads', 'ad-network' ),
						value: a.ads || 'source',
						options: [
							{ value: 'source', label: __( 'As set for the source', 'ad-network' ) },
							{ value: 'off', label: __( 'No ads in this list', 'ad-network' ) },
							{ value: 'custom', label: __( 'Choose here', 'ad-network' ) },
						],
						onChange: function ( v ) { set( { ads: v } ); },
						help: __( 'The source\'s setting is under Ads → Settings → Content sources.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					'custom' !== a.ads ? null : el( RangeControl, {
						label: __( 'One ad after every … items', 'ad-network' ),
						value: a.adsEvery || 4,
						min: 1,
						max: 20,
						onChange: function ( v ) { set( { adsEvery: v || 4 } ); },
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					'custom' !== a.ads ? null : el( SelectControl, {
						label: __( 'Ad category', 'ad-network' ),
						value: a.adsCategory,
						options: [ { value: '', label: __( 'All ads (choose a size)', 'ad-network' ) } ].concat( cfg.categories ),
						onChange: function ( v ) { set( { adsCategory: v } ); },
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					'custom' !== a.ads ? null : el( SelectControl, {
						label: __( 'Ad size', 'ad-network' ),
						value: a.adsSize,
						options: [ { value: '', label: __( 'Any size (needs a category)', 'ad-network' ) } ].concat( cfg.sizes ),
						onChange: function ( v ) { set( { adsSize: v } ); },
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					'custom' === a.ads && ! a.adsCategory && ! a.adsSize
						? el( Notice, { status: 'warning', isDismissible: false }, __( 'Choose a category or a size, or no ads can be shown.', 'ad-network' ) )
						: null
				)
			),
			el( 'span', { className: 'adn-block-placeholder__title' }, __( 'Content source', 'ad-network' ) ),
			el( 'span', { className: 'adn-block-placeholder__summary' }, summary ),
			el( 'span', { className: 'adn-block-placeholder__note' }, __( 'A random pick appears here on the site, with newer items more likely.', 'ad-network' ) )
		);
	}

	function label( list, value, fallback ) {
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].value === value ) {
				return list[ i ].label;
			}
		}
		return fallback;
	}

	function edit( props ) {
		if ( 'source' === props.attributes.show ) {
			return editSource( props );
		}
		var a = props.attributes;
		var set = props.setAttributes;

		var categoryOptions = [ { value: '', label: __( 'All ads (choose a size)', 'ad-network' ) } ].concat( cfg.categories );
		var sizeOptions = [ { value: '', label: __( 'Any size (the page shifts when the ad loads)', 'ad-network' ) } ].concat( cfg.sizes );
		var mobileOptions = [
			{ value: '', label: __( 'Same as above', 'ad-network' ) },
			{ value: 'none', label: __( 'Hide on phones', 'ad-network' ) },
		].concat( cfg.sizes );

		var placementOptions = [ { value: '', label: __( 'None: choose a category and size below', 'ad-network' ) } ].concat(
			cfg.placements.map( function ( p ) {
				return { value: p.value, label: p.enabled ? p.label : sprintf( /* translators: %s: placement name */ __( '%s (turned off)', 'ad-network' ), p.label ) };
			} )
		);
		var placement = null;
		cfg.placements.forEach( function ( p ) {
			if ( p.value === a.placement ) {
				placement = p;
			}
		} );

		var incomplete = ! a.placement && ! a.category && ! a.size;
		var missingCategory = a.category && ! cfg.categories.some( function ( c ) {
			return c.value === a.category;
		} );

		var summary = incomplete
			? __( 'Choose a placement, a category or a size in the block settings.', 'ad-network' )
			: a.placement
			? sprintf(
				/* translators: %s: placement name */
				__( 'Placement: %s', 'ad-network' ),
				placement ? placement.label : a.placement
			)
			: sprintf(
				/* translators: 1: category name, 2: size */
				__( '%1$s · %2$s', 'ad-network' ),
				a.category ? label( cfg.categories, a.category, a.category ) : __( 'All ads', 'ad-network' ),
				a.size ? label( cfg.sizes, a.size, a.size ) : __( 'Any size', 'ad-network' )
			);

		return el(
			'div',
			useBlockProps( { className: 'adn-block-placeholder' + ( incomplete ? ' is-incomplete' : '' ) } ),
			el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Ad spot', 'ad-network' ) },
					showControl( a, set ),
					el( SelectControl, {
						label: __( 'Placement', 'ad-network' ),
						value: a.placement,
						options: placementOptions,
						onChange: function ( v ) { set( { placement: v } ); },
						help: __( 'Use a placement\'s category and sizes from Ads → Settings → Placements. Changing them there changes every spot that uses it.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					a.placement && placement && ! placement.enabled
						? el( Notice, { status: 'warning', isDismissible: false }, __( 'This placement is turned off in Ads → Settings, so the spot shows nothing.', 'ad-network' ) )
						: null,
					a.placement && ! placement
						? el( Notice, { status: 'warning', isDismissible: false }, __( 'This placement no longer exists, so the spot shows nothing.', 'ad-network' ) )
						: null,
					a.placement ? null : el( SelectControl, {
						label: __( 'Category', 'ad-network' ),
						value: a.category,
						options: categoryOptions,
						onChange: function ( v ) { set( { category: v } ); },
						help: cfg.categories.length ? null : __( 'No ad categories yet. Add them under Ads → Categories.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					a.placement ? null : el( SelectControl, {
						label: __( 'Size', 'ad-network' ),
						value: a.size,
						options: sizeOptions,
						onChange: function ( v ) { set( { size: v } ); },
						help: __( 'A size reserves the space, so the page doesn\'t move. Any size shows every ad in the category.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					a.placement ? null : el( SelectControl, {
						label: __( 'On phones', 'ad-network' ),
						value: a.mobile,
						options: mobileOptions,
						onChange: function ( v ) { set( { mobile: v } ); },
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					! a.placement && missingCategory
						? el( Notice, { status: 'warning', isDismissible: false }, cfg.unknownAny
							? __( 'This category no longer exists, so the spot shows any ad (of its size, if it has one).', 'ad-network' )
							: __( 'This category no longer exists, so the spot shows nothing.', 'ad-network' ) )
						: null
				)
			),
			el( 'span', { className: 'adn-block-placeholder__title' }, __( 'Ad spot', 'ad-network' ) ),
			el( 'span', { className: 'adn-block-placeholder__summary' }, summary ),
			el( 'span', { className: 'adn-block-placeholder__note' }, __( 'A random ad appears here on the site. Higher-rated ads come up more often.', 'ad-network' ) )
		);
	}

	wp.blocks.registerBlockType( 'ad-network/ad-spot', {
		edit: edit,
		save: function () {
			return null;
		},
	} );
}( window.wp ) );
