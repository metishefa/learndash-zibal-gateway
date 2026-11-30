/**
 * LearnDash Modern course sidebar integration.
 *
 * Guests: preserve LearnDash content/access controls, but replace the visual
 * sales/status area (.ld-enrollment) with the Zibal price/login/signup card.
 * Signed-in visitors: keep the LearnDash markup and insert only our checkout.
 */
(function () {
    'use strict';

    function positionCheckout() {
        var sidebar = document.querySelector( '.ld-enrollment' );
        var guestCheckout = document.querySelector( '.ld-zibal-checkout--guest' );
        var checkout = guestCheckout || document.querySelector( '.ld-zibal-checkout--auto' );

        if ( ! checkout || ! sidebar ) {
            return false;
        }

        if ( guestCheckout ) {
            // Do not affect authenticated users, or LearnDash lessons/tabs.
            var panel = sidebar.querySelector( '.ld-zibal-tab-bar' );
            if ( ! panel ) {
                panel = document.createElement( 'div' );
                panel.className = 'ld-tab-bar ld-zibal-tab-bar';
                panel.setAttribute( 'dir', 'rtl' );
            }

            // Move our actual checkout, including course variations and both
            // account links; do not clone forms or create duplicate controls.
            panel.appendChild( guestCheckout );
            sidebar.appendChild( panel );
            sidebar.classList.add( 'ld-zibal-enrollment-replaced' );
            return true;
        }

        var pricing = sidebar.querySelector( '.ld-enrollment__pricing' );
        if ( pricing ) {
            pricing.appendChild( checkout );
        } else if ( checkout.classList.contains( 'ld-zibal-checkout--closed' ) ) {
            sidebar.appendChild( checkout );
        }

        if ( checkout.classList.contains( 'ld-zibal-checkout--closed' ) ) {
            var selectors = '.ld-enrollment__status, .ld-enrollment__status-label, .ld-enrollment__message, .ld-enrollment__description';
            Array.prototype.forEach.call( sidebar.querySelectorAll( selectors ), function ( el ) {
                if ( el.contains( checkout ) || el.querySelector( 'a, button, form' ) ) {
                    return;
                }
                var message = ( el.textContent || '' ).replace( /\s+/g, ' ' ).trim();
                if ( [ 'بسته', 'این دوره در حال حاضر بسته است', 'بسته این دوره در حال حاضر بسته است', 'Closed', 'This course is currently closed' ].indexOf( message ) !== -1 ) {
                    el.classList.add( 'ld-zibal-closed-status-hidden' );
                }
            } );
        }
        return true;
    }

    function initialize() {
        if ( positionCheckout() ) {
            return;
        }
        // Some LearnDash Modern templates render the sidebar asynchronously.
        // Observe briefly and stop after successful placement.
        var observer = new MutationObserver( function () {
            if ( positionCheckout() ) {
                observer.disconnect();
                clearTimeout( stop );
            }
        } );
        observer.observe( document.body, { childList: true, subtree: true } );
        var stop = setTimeout( function () { observer.disconnect(); }, 5000 );
    }

    if ( 'loading' === document.readyState ) {
        document.addEventListener( 'DOMContentLoaded', initialize );
    } else {
        initialize();
    }
}());

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]