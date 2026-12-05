/**
 * Ad Network settings: "Add another" rows for custom sizes and placements, and the hook fields
 * shown only for placements that go on a theme hook. Works without it: there's always one blank
 * row to fill in.
 */
( function () {
	'use strict';

	var added = 0;

	function toggleHook( row ) {
		var select = row.querySelector( '[data-adn-location]' );
		var fields = row.querySelector( '[data-adn-hook-fields]' );
		if ( select && fields ) {
			fields.hidden = 'hook' !== select.value;
		}
	}

	function addRow( table ) {
		var template = table.querySelector( 'tr[data-adn-template]' );
		if ( ! template ) {
			return;
		}
		var row = template.cloneNode( true );
		row.removeAttribute( 'data-adn-template' );
		var index = 'new' + ( ++added );
		row.querySelectorAll( 'input, select' ).forEach( function ( field ) {
			// Field names end in [{index}][{field}]: give the copy its own index.
			field.name = field.name.replace( /\[[^\]]*\](\[[a-z_]+\])$/, '[' + index + ']$1' );
			if ( 'SELECT' === field.tagName ) {
				field.selectedIndex = 0;
			} else if ( 'number' === field.type && /priority/.test( field.name ) ) {
				field.value = '10';
			} else if ( 'checkbox' !== field.type ) {
				field.value = '';
			}
		} );
		template.parentNode.appendChild( row );
		toggleHook( row );
		var first = row.querySelector( 'input[type="text"]' );
		if ( first ) {
			first.focus();
		}
	}

	document.querySelectorAll( '[data-adn-repeater]' ).forEach( function ( table ) {
		table.querySelectorAll( 'tbody tr' ).forEach( toggleHook );
		table.addEventListener( 'change', function ( event ) {
			if ( event.target.matches( '[data-adn-location]' ) ) {
				toggleHook( event.target.closest( 'tr' ) );
			}
		} );
		var button = table.parentNode.querySelector( '[data-adn-add-row]' );
		if ( button ) {
			button.addEventListener( 'click', function () {
				addRow( table );
			} );
		}
	} );
}() );
