/**
 * Admin behaviour for Auto Redirect Cleaner.
 */
( function () {
	'use strict';

	/**
	 * Copies a URL to the clipboard and gives temporary feedback.
	 *
	 * @param {HTMLElement} button Clicked copy button.
	 */
	function copyUrl( button ) {
		const url = button.getAttribute( 'data-url' );

		if ( ! url || ! navigator.clipboard ) {
			return;
		}

		navigator.clipboard.writeText( url ).then( function () {
			const original = button.getAttribute( 'title' );
			button.setAttribute( 'title', button.getAttribute( 'data-copied-label' ) || 'Copied!' );

			window.setTimeout( function () {
				button.setAttribute( 'title', original );
			}, 1500 );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.arc-copy-url' ).forEach( function ( button ) {
			button.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				copyUrl( button );
			} );
		} );

		document.querySelectorAll( '[data-arc-confirm]' ).forEach( function ( control ) {
			control.addEventListener( 'click', function ( event ) {
				if ( ! window.confirm( control.getAttribute( 'data-arc-confirm' ) ) ) {
					event.preventDefault();
				}
			} );
		} );
	} );
}() );
