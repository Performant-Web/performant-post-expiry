/* global jQuery */
( function ( $ ) {
	const inline = window.inlineEditPost;
	const template = document.getElementById( 'perfexpiry-quick-template' );
	if ( ! inline || ! template ) {
		return;
	}

	// Core's own edit(): we run after it so the row exists, then fill our fields from the hidden values.
	const coreEdit = inline.edit;
	inline.edit = function ( id ) {
		coreEdit.apply( this, arguments );
		const postId =
			typeof id === 'object' ? inline.getId( id ) : String( id );
		const row = $( '#edit-' + postId );
		const data = $( '#inline_' + postId );
		row.find( '.perfexpiry-quick' ).remove();
		// No hidden values means a draft, a scheduled post, or someone who cannot edit it: no field.
		if ( ! row.length || ! data.find( '.perfexpiry_on' ).length ) {
			return;
		}
		const box = $( template.content.cloneNode( true ) ).children();
		const text = ( name ) => data.find( '.perfexpiry_' + name ).text();
		box.find( '[name=perfexpiry_on]' ).prop(
			'checked',
			'' !== text( 'on' )
		);
		box.find( '[name=perfexpiry_date]' ).val( text( 'date' ) );
		box.find( '[name=perfexpiry_time]' ).val( text( 'time' ) );
		box.find(
			'[name=perfexpiry_action][value=' + text( 'action' ) + ']'
		).prop( 'checked', true );
		if ( '' !== text( 'role' ) ) {
			box.find( ':input' ).prop( 'disabled', true );
			box.find( '.perfexpiry-special' ).prop( 'hidden', false );
		}
		row.find( '.inline-edit-col-right' ).last().after( box );
	};

	// The saved row comes back by Ajax; show a refusal under it.
	$( document ).ajaxSuccess( function ( event, xhr, settings ) {
		const params = new URLSearchParams( String( settings.data || '' ) );
		if ( params.get( 'action' ) !== 'inline-save' ) {
			return;
		}
		const postId = params.get( 'post_ID' );
		const message = $( '#inline_' + postId )
			.find( '.perfexpiry_error' )
			.text();
		if ( ! message ) {
			return;
		}
		const cells = $( '#post-' + postId ).children( 'td, th' ).length || 1;
		$( '#perfexpiry-error-' + postId ).remove();
		$( '#post-' + postId ).after(
			$( '<tr>', { id: 'perfexpiry-error-' + postId } ).append(
				$( '<td>', { colspan: cells } ).append(
					$( '<p>', {
						class: 'notice notice-error inline',
						text: message,
					} )
				)
			)
		);
		wp.a11y.speak( message, 'assertive' );
	} );
} )( jQuery );

/* Bulk Edit: place the fieldset in core's panel and show the date fields only for "Set a date". */
( function ( $ ) {
	const template = document.getElementById( 'perfexpiry-bulk-template' );
	const panel = $( '#bulk-edit' );
	if ( ! template || ! panel.length ) {
		return;
	}
	const box = $( template.content.cloneNode( true ) ).children();
	const choice = box.find( '[name=perfexpiry_bulk]' );
	choice.on( 'change', function () {
		box.find( '.perfexpiry-bulk-fields' ).prop(
			'hidden',
			'set' !== choice.val()
		);
	} );
	panel.find( '.inline-edit-col-right' ).last().after( box );
} )( jQuery );
