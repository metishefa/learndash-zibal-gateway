/**
 * Zibal Payment Gateway for LearnDash - frontend.
 *
 * LearnDash's Modern course pages render the sidebar price box from a
 * template with no hook to inject into, so the automatically placed
 * checkout is rendered with the course content and moved into the
 * price box (.ld-enrollment__pricing) once the page loads. If that
 * box is not on the page, the checkout simply stays where it was
 * rendered.
 */
document.addEventListener( 'DOMContentLoaded', function () {
	var checkout = document.querySelector( '.ld-zibal-checkout--auto' );
	if ( ! checkout ) {
		return;
	}
	var pricing = document.querySelector( '.ld-enrollment__pricing' );
	if ( ! pricing ) {
		return;
	}
	pricing.appendChild( checkout );
} );
