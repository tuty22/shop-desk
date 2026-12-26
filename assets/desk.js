( function () {
	// Shows only the fields the chosen courier and way of delivery need.
	var courier = document.getElementById( 'sd-courier' ), way = document.getElementById( 'sd-way' );
	function refresh() {
		var ways = ( courier.selectedOptions[ 0 ].dataset.ways || '' ).split( ' ' );
		Array.prototype.forEach.call( way.options, function ( option ) {
			option.hidden = option.disabled = ways.indexOf( option.value ) < 0;
		} );
		if ( way.selectedOptions[ 0 ] && way.selectedOptions[ 0 ].disabled ) {
			way.value = ways[ 0 ];
		}
		document.querySelectorAll( '[data-way]' ).forEach( function ( field ) {
			field.hidden = ( field.dataset.way === 'address' ) !== ( way.value === 'address' );
		} );
	}
	if ( courier && way ) {
		courier.addEventListener( 'change', refresh );
		way.addEventListener( 'change', refresh );
		refresh();
	}
	document.querySelectorAll( '.shop-desk form' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( form.dataset.ask && ! window.confirm( form.dataset.ask ) ) {
				event.preventDefault();
				return;
			}
			if ( form.target !== '_blank' ) {
				setTimeout( function () {
					form.querySelectorAll( 'button' ).forEach( function ( button ) { button.disabled = true; } );
				}, 0 );
			}
		} );
	} );
}() );
