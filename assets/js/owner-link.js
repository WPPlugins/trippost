/* Trippost: link the owner's iPhone. The code is made only when asked.
 * On an iPhone or iPad the trippost:// link opens the app; elsewhere it is shown as a QR code. */
( function () {
	var d = window.trippostOwner;
	var button = document.getElementById( 'tp-owner-link' );
	var box = document.getElementById( 'tp-owner-qr' );
	if ( ! d || ! button || ! box || typeof qrcode !== 'function' ) {
		return;
	}
	var ios = /iPhone|iPad|iPod/.test( navigator.userAgent ) ||
		( navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1 );
	var timer, poll;

	function say( text ) {
		clearInterval( poll );
		box.innerHTML = '';
		var p = document.createElement( 'p' );
		p.textContent = text;
		box.appendChild( p );
	}

	function ask( action ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( '_ajax_nonce', d.nonce );
		return fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	// While the QR code is shown, ask every few seconds whether the app has used it.
	function watch( since ) {
		clearInterval( poll );
		poll = setInterval( function () {
			ask( 'trippost_owner_status' ).then( function ( res ) {
				if ( res && res.success && res.data.linked > since ) {
					clearTimeout( timer );
					say( d.done );
					box.firstChild.className = 'tp-owner-done';
				}
			} ).catch( function () {} );
		}, 3000 );
	}

	button.addEventListener( 'click', function () {
		button.disabled = true;
		ask( 'trippost_owner_link' )
			.then( function ( res ) {
				button.disabled = false;
				if ( ! res || ! res.success || ! res.data || ! res.data.link ) {
					say( d.error );
					return;
				}
				if ( ios ) {
					window.location.href = res.data.link;
					return;
				}
				var qr = qrcode( 0, 'M' );
				qr.addData( res.data.link );
				qr.make();
				box.innerHTML = qr.createSvgTag( { cellSize: 5, margin: 4, alt: d.alt } );
				var p = document.createElement( 'p' );
				p.textContent = d.scan;
				box.appendChild( p );
				watch( res.data.linked || 0 );
				clearTimeout( timer );
				timer = setTimeout( function () {
					say( d.expired );
				}, res.data.ttl * 1000 );
			} )
			.catch( function () {
				button.disabled = false;
				say( d.error );
			} );
	} );
} )();
