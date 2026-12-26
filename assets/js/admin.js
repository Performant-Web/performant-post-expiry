/* Waiting tab: Cancel and Run overdue now. Plain JS on wp.apiFetch, no build step (SPEC §9). */
( function ( wp, config ) {
	const { __, sprintf } = wp.i18n;
	const notices = document.getElementById( 'perfexpiry-notices' );
	const STORED = 'perfexpiryNotice';

	function notice( text, kind, retry ) {
		notices.textContent = '';
		const box = document.createElement( 'div' );
		box.className = 'notice notice-' + kind + ' inline';
		box.setAttribute( 'role', kind === 'error' ? 'alert' : 'status' );
		const p = document.createElement( 'p' );
		p.textContent = text;
		box.appendChild( p );
		if ( retry ) {
			const again = document.createElement( 'button' );
			again.type = 'button';
			again.className = 'button';
			again.textContent = __( 'Try again', 'performant-post-expiry' );
			again.addEventListener( 'click', retry );
			p.appendChild( document.createTextNode( ' ' ) );
			p.appendChild( again );
		}
		notices.appendChild( box );
	}

	// POST to one of our routes; an error shows its text and a Try again that repeats the call.
	function call( rest, done ) {
		function attempt() {
			notices.textContent = '';
			wp.apiFetch( {
				path: '/' + config.namespace + rest,
				method: 'POST',
			} )
				.then( done )
				.catch( ( error ) => {
					const fallback = __(
						'Something went wrong.',
						'performant-post-expiry'
					);
					notice(
						( error && error.message ) || fallback,
						'error',
						attempt
					);
				} );
		}
		attempt();
	}

	function remember( text ) {
		try {
			window.sessionStorage.setItem( STORED, text );
		} catch {
			notice( text, 'success' );
		}
	}

	function showRemembered() {
		try {
			const saved = window.sessionStorage.getItem( STORED );
			if ( saved ) {
				window.sessionStorage.removeItem( STORED );
				notice( saved, 'success' );
			}
		} catch {
			// Storage is blocked: the notice was shown at once instead.
		}
	}

	const run = document.getElementById( 'perfexpiry-run' );
	if ( run ) {
		run.hidden = false;
		run.addEventListener( 'click', () => {
			call( '/run', ( out ) => {
				const left = out.left || 0;
				const expired = sprintf(
					/* translators: %d: number of items expired. */
					__( 'Expired %d.', 'performant-post-expiry' ),
					out.expired
				);
				const rest = sprintf(
					/* translators: %d: number of items still overdue. */
					__( '%d still overdue.', 'performant-post-expiry' ),
					left
				);
				remember( left ? expired + ' ' + rest : expired );
				window.location.reload();
			} );
		} );
	}

	showRemembered();

	document.querySelectorAll( '.perfexpiry-cancel' ).forEach( ( button ) => {
		button.hidden = false;
		button.addEventListener( 'click', () => {
			call( '/items/' + button.dataset.id + '/cancel', () => {
				const row = button.closest( 'tr' );
				if ( row ) {
					row.remove();
				}
				notice(
					__(
						'Cancelled. The status was not changed.',
						'performant-post-expiry'
					),
					'success'
				);
			} );
		} );
	} );
} )( window.wp, window.perfexpiryAdmin );
