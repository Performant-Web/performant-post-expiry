( function () {
	const { registerPlugin } = wp.plugins;
	const { PluginDocumentSettingPanel } = wp.editor;
	const {
		ToggleControl,
		TextControl,
		RadioControl,
		Notice,
		CheckboxControl,
	} = wp.components;
	const { useSelect, useDispatch } = wp.data;
	const { createElement: el, useState } = wp.element;
	const { getDate, dateI18n } = wp.date;
	const { __, sprintf } = wp.i18n;
	const config = window.perfexpiryEditor || {};
	const INPUT = 'Y-m-d\\TH:i';

	// Site-time "YYYY-MM-DD" and "HH:mm" for a Unix time, or empty strings.
	function toFields( unix ) {
		if ( ! unix ) {
			return { date: '', time: '' };
		}
		const [ date, time ] = dateI18n( INPUT, new Date( unix * 1000 ) ).split(
			'T'
		);
		return { date, time };
	}

	// Unix time for a site-time date and time, or an error message.
	function toUnix( date, time ) {
		if ( ! date || ! time ) {
			return {
				error: __(
					'Enter a date and a time.',
					'performant-post-expiry'
				),
			};
		}
		const wanted = date + 'T' + time;
		const parsed = getDate( wanted );
		if ( isNaN( parsed.getTime() ) ) {
			return {
				error: __(
					'Enter a date and a time.',
					'performant-post-expiry'
				),
			};
		}
		// A time the clocks skip does not come back as typed.
		if ( dateI18n( INPUT, parsed ) !== wanted ) {
			return {
				error: sprintf(
					/* translators: %s: the nearest valid time, H:i. */
					__(
						"That time does not exist on this date in the site's time zone (the clocks go forward). The nearest valid time is %s.",
						'performant-post-expiry'
					),
					dateI18n( 'H:i', parsed )
				),
			};
		}
		return { unix: Math.floor( parsed.getTime() / 1000 ) };
	}

	function offsetLabel( ms ) {
		const seconds = parseInt( dateI18n( 'Z', new Date( ms ) ), 10 );
		if ( ! seconds ) {
			return 'UTC';
		}
		const abs = Math.abs( seconds );
		const minutes = Math.floor( ( abs % 3600 ) / 60 );
		return (
			'UTC' +
			( seconds < 0 ? '-' : '+' ) +
			Math.floor( abs / 3600 ) +
			( minutes ? ':' + String( minutes ).padStart( 2, '0' ) : '' )
		);
	}

	// The same rules as Validator::check(), minus the ones only the server can know.
	function refusal( unix, publishUnix, role, confirmed ) {
		if ( unix <= Math.floor( Date.now() / 1000 ) ) {
			return __(
				'Choose a time in the future.',
				'performant-post-expiry'
			);
		}
		if ( publishUnix && unix <= publishUnix ) {
			return __(
				'The expiry must be after the publish date.',
				'performant-post-expiry'
			);
		}
		if ( role && ! confirmed ) {
			return sprintf(
				/* translators: 1: warning about the special page, 2: label of the tick box. */
				__(
					'%1$s Tick "%2$s" to set this date.',
					'performant-post-expiry'
				),
				config.notice,
				config.confirmLabel
			);
		}
		return '';
	}

	function Panel() {
		const {
			meta,
			status,
			date: postDate,
		} = useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			return {
				meta: editor.getEditedPostAttribute( 'meta' ) || {},
				status: editor.getEditedPostAttribute( 'status' ),
				date: editor.getEditedPostAttribute( 'date' ),
			};
		}, [] );
		const { editPost } = useDispatch( 'core/editor' );

		const stored = parseInt( meta._perfexpiry_at, 10 ) || 0;
		const initial = toFields( stored );
		const [ on, setOn ] = useState( stored > 0 );
		const [ date, setDate ] = useState( initial.date );
		const [ time, setTime ] = useState( initial.time );
		const [ action, setAction ] = useState(
			meta._perfexpiry_action || config.defaultAction
		);
		const [ confirmed, setConfirmed ] = useState(
			!! config.role && meta._perfexpiry_confirmed === config.role
		);
		const [ error, setError ] = useState( '' );

		let publishUnix = 0;
		if ( 'future' === status && postDate ) {
			publishUnix = Math.floor( getDate( postDate ).getTime() / 1000 );
		}

		// Check the fields; write the meta only when they pass, so a refusal never blocks the post's save.
		function apply( next ) {
			const values = { on, date, time, action, confirmed, ...next };
			setOn( values.on );
			setDate( values.date );
			setTime( values.time );
			setAction( values.action );
			setConfirmed( values.confirmed );

			if ( ! values.on ) {
				setError( '' );
				editPost( {
					meta: {
						_perfexpiry_at: 0,
						_perfexpiry_action: '',
						_perfexpiry_confirmed: '',
					},
				} );
				return;
			}
			if ( ! values.date && ! values.time ) {
				setError( '' );
				return;
			}
			const result = toUnix( values.date, values.time );
			const message =
				result.error ||
				refusal(
					result.unix,
					publishUnix,
					config.role,
					values.confirmed
				);
			setError( message );
			if ( message ) {
				return;
			}
			editPost( {
				meta: {
					_perfexpiry_at: result.unix,
					_perfexpiry_action: values.action,
					_perfexpiry_confirmed:
						config.role && values.confirmed ? config.role : '',
				},
			} );
		}

		const children = [
			el( ToggleControl, {
				key: 'on',
				label: __( 'Unpublish on a date', 'performant-post-expiry' ),
				checked: on,
				onChange: ( value ) => apply( { on: value } ),
			} ),
		];

		if ( on ) {
			children.push(
				el( TextControl, {
					key: 'date',
					type: 'date',
					label: __( 'Date', 'performant-post-expiry' ),
					value: date,
					onChange: ( value ) => apply( { date: value } ),
				} ),
				el( TextControl, {
					key: 'time',
					type: 'time',
					label: sprintf(
						/* translators: %s: UTC offset of the site, such as UTC+1. */
						__( 'Time (%s)', 'performant-post-expiry' ),
						offsetLabel( Date.now() )
					),
					value: time,
					onChange: ( value ) => apply( { time: value } ),
				} ),
				el( RadioControl, {
					key: 'action',
					label: __( 'When it expires', 'performant-post-expiry' ),
					selected: action,
					options: [
						{
							label: __( 'Draft', 'performant-post-expiry' ),
							value: 'draft',
						},
						{
							label: __( 'Private', 'performant-post-expiry' ),
							value: 'private',
						},
					],
					onChange: ( value ) => apply( { action: value } ),
				} )
			);
			if ( config.productText ) {
				children.push(
					el( 'p', { key: 'product' }, config.productText )
				);
			}
			if ( config.role ) {
				children.push(
					el(
						Notice,
						{
							key: 'notice',
							status: 'warning',
							isDismissible: false,
						},
						config.notice
					),
					el( CheckboxControl, {
						key: 'confirm',
						label: config.confirmLabel,
						checked: confirmed,
						onChange: ( value ) => apply( { confirmed: value } ),
					} )
				);
			}
			if ( error ) {
				children.push(
					el(
						Notice,
						{ key: 'error', status: 'error', isDismissible: false },
						error
					)
				);
			} else if ( stored > 0 ) {
				/* translators: %s: date and time with the UTC offset. */
				const toPrivate = __(
					'Goes to private on %s',
					'performant-post-expiry'
				);
				/* translators: %s: date and time with the UTC offset. */
				const toDraft = __(
					'Goes to draft on %s',
					'performant-post-expiry'
				);
				const line = 'private' === action ? toPrivate : toDraft;
				const when = new Date( stored * 1000 );
				children.push(
					el(
						'p',
						{ key: 'summary' },
						sprintf(
							line,
							dateI18n( 'j M Y, H:i', when ) +
								' (' +
								offsetLabel( stored * 1000 ) +
								')'
						)
					)
				);
			}
		}

		return el(
			PluginDocumentSettingPanel,
			{
				name: 'perfexpiry',
				title: __( 'Expiry', 'performant-post-expiry' ),
				className: 'perfexpiry-panel',
			},
			children
		);
	}

	if ( config.republished ) {
		wp.data
			.dispatch( 'core/notices' )
			.createWarningNotice( config.republished, {
				id: 'perfexpiry-republished',
				isDismissible: true,
			} );
	}

	registerPlugin( 'perfexpiry', { render: Panel } );
} )();
