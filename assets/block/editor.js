/**
 * Ad Spot block (editor). Rendered on the server, so the editor shows a labelled placeholder
 * with the spot's settings instead of a live ad. No build step: uses the wp.* globals.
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
	var cfg = window.adnBlock || { categories: [], sizes: [] };

	function label( list, value, fallback ) {
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].value === value ) {
				return list[ i ].label;
			}
		}
		return fallback;
	}

	function edit( props ) {
		var a = props.attributes;
		var set = props.setAttributes;

		var categoryOptions = [ { value: '', label: __( 'All ads (choose a size)', 'ad-network' ) } ].concat( cfg.categories );
		var sizeOptions = [ { value: '', label: __( 'Any size (the page shifts when the ad loads)', 'ad-network' ) } ].concat( cfg.sizes );
		var mobileOptions = [
			{ value: '', label: __( 'Same as above', 'ad-network' ) },
			{ value: 'none', label: __( 'Hide on phones', 'ad-network' ) },
		].concat( cfg.sizes );

		var incomplete = ! a.category && ! a.size;
		var missingCategory = a.category && ! cfg.categories.some( function ( c ) {
			return c.value === a.category;
		} );

		var summary = incomplete
			? __( 'Choose a category or a size in the block settings.', 'ad-network' )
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
					el( SelectControl, {
						label: __( 'Category', 'ad-network' ),
						value: a.category,
						options: categoryOptions,
						onChange: function ( v ) { set( { category: v } ); },
						help: cfg.categories.length ? null : __( 'No ad categories yet. Add them under Ads → Categories.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					el( SelectControl, {
						label: __( 'Size', 'ad-network' ),
						value: a.size,
						options: sizeOptions,
						onChange: function ( v ) { set( { size: v } ); },
						help: __( 'A size reserves the space, so the page doesn\'t move. Any size shows every ad in the category.', 'ad-network' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					el( SelectControl, {
						label: __( 'On phones', 'ad-network' ),
						value: a.mobile,
						options: mobileOptions,
						onChange: function ( v ) { set( { mobile: v } ); },
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					missingCategory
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
