/**
 * netivo/wp-core author protection: before a post is saved with an author who doesn't count as
 * an author (e.g. an administrator), asks which author to assign it to.
 *
 * Settings come from window.ntAuthorProtection (AuthorProtection::enqueue_editor_assets()).
 * Whatever happens here, the server gives such a post the default author anyway.
 */
( function () {
	'use strict';

	var config = window.ntAuthorProtection;
	if ( ! config || ! config.canChoose || ! Array.isArray( config.authors ) || ! config.authors.length ) {
		return;
	}

	var allowed = config.authors.map( function ( author ) {
		return author.id;
	} );

	function isAllowed( id ) {
		return allowed.indexOf( parseInt( id, 10 ) ) !== -1;
	}

	function defaultChoice() {
		return isAllowed( config.defaultAuthor ) ? config.defaultAuthor : config.authors[ 0 ].id;
	}

	/**
	 * Block editor: a modal from the editor's own components, shown from editor.preSavePost
	 * (WordPress 6.6+). Throwing there cancels the save and shows the message as a notice.
	 */
	function initBlockEditor() {
		var wp = window.wp;
		if ( ! wp || ! wp.hooks || ! wp.data || ! wp.element || ! wp.components ) {
			return;
		}

		var el = wp.element.createElement;

		function askForAuthor() {
			return new Promise( function ( resolve ) {
				var host = document.createElement( 'div' );
				document.body.appendChild( host );

				var root = wp.element.createRoot ? wp.element.createRoot( host ) : null;

				function close( value ) {
					if ( root ) {
						root.unmount();
					} else {
						wp.element.unmountComponentAtNode( host );
					}
					host.remove();
					resolve( value );
				}

				function Dialog() {
					var state = wp.element.useState( String( defaultChoice() ) );
					var value = state[ 0 ];
					var setValue = state[ 1 ];

					return el(
						wp.components.Modal,
						{
							title: config.texts.title,
							onRequestClose: function () {
								close( null );
							},
							className: 'nt-author-protection',
						},
						el( 'p', null, config.texts.message ),
						el( wp.components.SelectControl, {
							label: config.texts.label,
							value: value,
							options: config.authors.map( function ( author ) {
								return { label: author.name, value: String( author.id ) };
							} ),
							onChange: setValue,
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
						} ),
						el(
							'div',
							{ style: { display: 'flex', justifyContent: 'flex-end', gap: '8px', marginTop: '24px' } },
							el(
								wp.components.Button,
								{
									variant: 'tertiary',
									onClick: function () {
										close( null );
									},
								},
								config.texts.cancel
							),
							el(
								wp.components.Button,
								{
									variant: 'primary',
									onClick: function () {
										close( parseInt( value, 10 ) );
									},
								},
								config.texts.confirm
							)
						)
					);
				}

				if ( root ) {
					root.render( el( Dialog ) );
				} else {
					wp.element.render( el( Dialog ), host );
				}
			} );
		}

		wp.hooks.addFilter( 'editor.preSavePost', 'netivo/author-protection', function ( edits, options ) {
			if ( options && ( options.isAutosave || options.isPreview ) ) {
				return edits;
			}

			var author = wp.data.select( 'core/editor' ).getEditedPostAttribute( 'author' );
			if ( isAllowed( author ) ) {
				return edits;
			}

			return askForAuthor().then( function ( chosen ) {
				if ( ! chosen ) {
					// The editor shows no "Updating failed" notice for this code; ours says why
					// (WordPress 7.2+ no longer adds the error's message to that notice).
					wp.data.dispatch( 'core/notices' ).createWarningNotice( config.texts.cancelled, {
						id: 'nt-author-protection',
					} );
					var error = new Error( config.texts.cancelled );
					error.code = 'rest_autosave_no_changes';
					throw error;
				}

				wp.data.dispatch( 'core/editor' ).editPost( { author: chosen } );

				return Object.assign( {}, edits, { author: chosen } );
			} );
		} );
	}

	/**
	 * Classic editor (and WooCommerce products): a <dialog> shown when the edit form is
	 * submitted with Publish/Update/Save Draft. The choice goes in post_author_override.
	 */
	function initClassicEditor() {
		var form = document.getElementById( 'post' );
		if ( ! form ) {
			return;
		}

		var confirmed = false;

		function currentAuthor() {
			var field = form.querySelector( '[name="post_author_override"]' );

			return field ? field.value : config.postAuthor;
		}

		function setAuthor( id ) {
			var field = form.querySelector( '[name="post_author_override"]' );
			if ( ! field ) {
				field = document.createElement( 'input' );
				field.type = 'hidden';
				field.name = 'post_author_override';
				form.appendChild( field );
			}

			if ( field.tagName === 'SELECT' && ! field.querySelector( 'option[value="' + id + '"]' ) ) {
				var option = document.createElement( 'option' );
				option.value = String( id );
				option.textContent = String( id );
				field.appendChild( option );
			}

			field.value = String( id );
		}

		function buildDialog() {
			var dialog = document.createElement( 'dialog' );
			dialog.className = 'nt-author-protection';
			dialog.style.maxWidth = '480px';
			dialog.style.padding = '24px';
			dialog.style.border = '0';
			dialog.style.borderRadius = '4px';
			dialog.style.boxShadow = '0 10px 40px rgba(0,0,0,.25)';

			var title = document.createElement( 'h2' );
			title.textContent = config.texts.title;
			title.style.marginTop = '0';

			var message = document.createElement( 'p' );
			message.textContent = config.texts.message;

			var label = document.createElement( 'label' );
			label.textContent = config.texts.label + ' ';
			var select = document.createElement( 'select' );
			config.authors.forEach( function ( author ) {
				var option = document.createElement( 'option' );
				option.value = String( author.id );
				option.textContent = author.name;
				select.appendChild( option );
			} );
			select.value = String( defaultChoice() );
			label.appendChild( select );

			var buttons = document.createElement( 'p' );
			buttons.style.display = 'flex';
			buttons.style.justifyContent = 'flex-end';
			buttons.style.gap = '8px';
			buttons.style.marginBottom = '0';

			var cancel = document.createElement( 'button' );
			cancel.type = 'button';
			cancel.className = 'button';
			cancel.textContent = config.texts.cancel;

			var confirm = document.createElement( 'button' );
			confirm.type = 'button';
			confirm.className = 'button button-primary';
			confirm.textContent = config.texts.confirm;

			buttons.appendChild( cancel );
			buttons.appendChild( confirm );

			dialog.appendChild( title );
			dialog.appendChild( message );
			dialog.appendChild( label );
			dialog.appendChild( buttons );
			document.body.appendChild( dialog );

			return { dialog: dialog, select: select, cancel: cancel, confirm: confirm };
		}

		// Capture phase, so this runs before WordPress's own submit handler, which skips its
		// work when the event's default was prevented.
		form.addEventListener(
			'submit',
			function ( event ) {
				var submitter = event.submitter;
				if ( confirmed || ! submitter || [ 'publish', 'save-post' ].indexOf( submitter.id ) === -1 ) {
					return;
				}

				if ( isAllowed( currentAuthor() ) ) {
					return;
				}

				event.preventDefault();
				event.stopImmediatePropagation();

				var ui = buildDialog();

				ui.cancel.addEventListener( 'click', function () {
					ui.dialog.close();
				} );
				ui.dialog.addEventListener( 'close', function () {
					ui.dialog.remove();
				} );
				ui.confirm.addEventListener( 'click', function () {
					setAuthor( ui.select.value );
					confirmed = true;
					ui.dialog.close();

					if ( typeof form.requestSubmit === 'function' ) {
						form.requestSubmit( submitter );
					} else {
						submitter.click();
					}
				} );

				ui.dialog.showModal();
			},
			true
		);
	}

	if ( config.mode === 'block' ) {
		initBlockEditor();
	} else if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initClassicEditor );
	} else {
		initClassicEditor();
	}
} )();
