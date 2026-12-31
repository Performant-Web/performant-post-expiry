/* Waiting tab: Cancel and Run overdue now. History tab: Undo. Plain JS on wp.apiFetch, no build step (SPEC §9). */
( function ( wp, config ) {
	const { __, sprintf } = wp.i18n;
	const notices = document.getElementById( 'perfexpiry-notices' );
	const STORED = 'perfexpiryNotice';
	const ERROR_ID = 'perfexpiry-notify-address-error';
	const HELP_ID = 'perfexpiry-notify-address-help';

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
	// An optional handled( error ) returns true when it has shown the error itself (no notice, no retry).
	function call( rest, done, data, handled ) {
		function attempt() {
			// Clear the last message first, so a failed earlier attempt does not stay up while this one runs.
			notices.textContent = '';
			wp.apiFetch( {
				path: '/' + config.namespace + rest,
				method: 'POST',
				data,
			} )
				.then( done )
				.catch( ( error ) => {
					if ( handled && handled( error ) ) {
						return;
					}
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

	// The settings section: enable its boxes and show Save; Save posts the ticked types, the keep-data box and the email settings.
	const settings = document.getElementById( 'perfexpiry-settings' );
	if ( settings ) {
		settings
			.querySelectorAll( 'input[type="checkbox"], input[type="email"]' )
			.forEach( ( box ) => {
				box.disabled = false;
			} );
		const save = document.getElementById( 'perfexpiry-settings-save' );
		const addressInput = settings.querySelector(
			'input[name="perfexpiry_notify_address"]'
		);
		save.hidden = false;
		save.addEventListener( 'click', () => {
			clearAddressError( addressInput );
			const postTypes = Array.from(
				settings.querySelectorAll(
					'input[name="perfexpiry_post_types[]"]:checked'
				)
			).map( ( box ) => box.value );
			const keepData = settings.querySelector(
				'input[name="perfexpiry_keep_data"]'
			).checked;
			const notify = settings.querySelector(
				'input[name="perfexpiry_notify"]'
			).checked;
			call(
				'/settings',
				() => {
					notice(
						__( 'Saved.', 'performant-post-expiry' ),
						'success'
					);
				},
				{
					post_types: postTypes,
					keep_data: keepData,
					notify,
					notify_address: addressInput.value,
				},
				( error ) => {
					// The address error belongs at its field (SPEC F12), not in the notices above the list.
					if ( ! error || error.code !== 'perfexpiry_bad_email' ) {
						return false;
					}
					showAddressError( addressInput, error.message );
					return true;
				}
			);
		} );
	}

	function clearAddressError( input ) {
		const old = document.getElementById( ERROR_ID );
		if ( old ) {
			old.remove();
		}
		input.removeAttribute( 'aria-invalid' );
		input.setAttribute( 'aria-describedby', HELP_ID );
	}

	function showAddressError( input, message ) {
		const p = document.createElement( 'p' );
		p.className = 'perfexpiry-field-error';
		p.id = ERROR_ID;
		p.textContent = message;
		input.closest( 'p' ).insertAdjacentElement( 'afterend', p );
		input.setAttribute( 'aria-invalid', 'true' );
		input.setAttribute( 'aria-describedby', HELP_ID + ' ' + ERROR_ID );
		input.focus();
	}

	document.querySelectorAll( '.perfexpiry-undo' ).forEach( ( button ) => {
		button.hidden = false;
		button.addEventListener( 'click', () => {
			const question = sprintf(
				/* translators: 1: the item's title, 2: the status it goes back to. */
				__( 'Put "%1$s" back to %2$s?', 'performant-post-expiry' ),
				button.dataset.title,
				button.dataset.from
			);
			// A native confirm: design-guidance favours core patterns over a custom dialog.
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( question ) ) {
				return;
			}
			const row = button.closest( 'tr' );
			const note = button.nextElementSibling;
			function attempt() {
				note.textContent = '';
				wp.apiFetch( {
					path:
						'/' +
						config.namespace +
						'/history/' +
						button.dataset.row +
						'/undo',
					method: 'POST',
				} )
					.then( () => {
						row.querySelector( '.perfexpiry-result' ).textContent =
							__( 'Undone', 'performant-post-expiry' );
						note.remove();
						button.remove();
					} )
					.catch( ( error ) => {
						note.textContent =
							( error && error.message ) ||
							__(
								'Something went wrong.',
								'performant-post-expiry'
							);
						// A 409 is an answer, not a failure: no retry for it.
						if (
							error &&
							error.data &&
							error.data.status === 409
						) {
							return;
						}
						const again = document.createElement( 'button' );
						again.type = 'button';
						again.className = 'button';
						again.textContent = __(
							'Try again',
							'performant-post-expiry'
						);
						again.addEventListener( 'click', attempt );
						note.appendChild( document.createTextNode( ' ' ) );
						note.appendChild( again );
					} );
			}
			attempt();
		} );
	} );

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

	const copy = document.getElementById( 'perfexpiry-diagnostics-copy' );
	const field = document.getElementById( 'perfexpiry-diagnostics-text' );
	const status = document.getElementById( 'perfexpiry-diagnostics-status' );
	if ( copy && field && status && window.navigator.clipboard ) {
		copy.hidden = false;
		copy.addEventListener( 'click', () => {
			window.navigator.clipboard.writeText( field.value ).then(
				() => {
					status.textContent = __(
						'Copied.',
						'performant-post-expiry'
					);
				},
				() => {
					status.textContent = __(
						"Couldn't copy. Select the text and copy it.",
						'performant-post-expiry'
					);
				}
			);
		} );
	}
} )( window.wp, window.perfexpiryAdmin );
