/* "Test connection" button on the settings page. */
( function () {
	var cfg = window.ssfsSettings, btn = document.getElementById( 'ssfs-test' );
	if ( ! cfg || ! btn ) { return; }
	btn.addEventListener( 'click', function () {
		var out = document.getElementById( 'ssfs-test-result' ), sel = document.getElementById( 'ssfs-location' ), body = new FormData();
		body.append( 'action', 'ssfs_test_connection' );
		body.append( '_ajax_nonce', cfg.nonce );
		body.append( 'token', document.getElementById( 'ssfs-token' ).value );
		body.append( 'env', document.getElementById( 'ssfs-env' ).value );
		out.textContent = '…';
		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				var d = j && j.data ? j.data : {};
				out.textContent = d.message || '';
				if ( j && j.success && d.locations ) {
					var cur = sel.value;
					while ( sel.options.length > 1 ) { sel.remove( 1 ); }
					d.locations.forEach( function ( l ) {
						var o = document.createElement( 'option' );
						o.value = l.id; o.textContent = l.name; o.selected = ( l.id === cur );
						sel.appendChild( o );
					} );
				}
			} )
			.catch( function () { out.textContent = cfg.failed; } );
	} );
}() );
