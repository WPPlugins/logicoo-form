/**
 * Formulario frontend — enhancement JS di "Salva e continua più tardi"
 * (SV-002/SV-003/SV-005).
 *
 * Attivo solo se il formulario ha `save_continue_enabled` (attributo
 * `data-save-continue-enabled` su `.logicoo-form`, stesso principio dei
 * flag esistenti `data-summary-enabled`/ecc., `docs/ARCHITECTURE.md` §19.9).
 * A differenza di ogni altro modulo di enhancement di questo file (sempre un
 * miglioramento di un percorso già funzionante senza JavaScript), questa
 * funzionalità **richiede** JavaScript per intero (SV-012, stessa eccezione
 * già accettata per reCAPTCHA/Firma digitale): nessun percorso POST classico
 * equivalente esiste lato server (`SaveContinue\SaveProgressHandler`, solo
 * AJAX).
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF, data ) {
	'use strict';

	var i18n = ( data && data.i18n ) || {};

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {Object|null} `{entryData, pageIndex}` o `null` se assente/malformato.
	 */
	function parseResumeConfig( rootEl ) {
		var raw = rootEl.getAttribute( 'data-lf-resume' );

		if ( ! raw ) {
			return null;
		}

		try {
			var parsed = JSON.parse( raw );

			return parsed && 'object' === typeof parsed ? parsed : null;
		} catch ( error ) {
			return null;
		}
	}

	/**
	 * Toglie il token di ripresa dalla barra degli indirizzi dopo che il server
	 * l'ha già letto (M-21): non resta nella cronologia, nei segnalibri, né
	 * in un link copiato. Il token, se valido, viaggia ormai in un campo
	 * nascosto del form (`logicoo_form_resume_token`).
	 *
	 * @return {void}
	 */
	function stripResumeToken() {
		if ( ! window.history || 'function' !== typeof window.history.replaceState || 'function' !== typeof window.URL ) {
			return;
		}

		try {
			var url = new window.URL( window.location.href );

			if ( ! url.searchParams.has( 'logicoo_form_resume' ) ) {
				return;
			}

			url.searchParams.delete( 'logicoo_form_resume' );
			window.history.replaceState( window.history.state, '', url.toString() );
		} catch ( error ) {
			// URL non analizzabile: il token resta, nessun altro effetto.
		}
	}

	/**
	 * Prefilla ogni campo noto presente in `entryData` — chiamato **prima**
	 * di `Controller.prototype.applyConditions()`/`applyCalculations()`
	 * (`docs/ARCHITECTURE.md` §19.9), così condizioni e calcoli vedono già i
	 * valori ripristinati al primo giro, non i default vuoti del markup.
	 *
	 * @param {Object} controller Istanza `Controller` (`form-core.js`).
	 * @param {Object} entryData  Valori salvati, indicizzati per id campo.
	 * @return {void}
	 */
	function prefillFields( controller, entryData ) {
		// Copia: ripristinare un gruppo cambia le righe e quindi `controller.fieldConfigs`.
		controller.fieldConfigs.slice().forEach( function ( field ) {
			if ( field._lf_parent || ! Object.prototype.hasOwnProperty.call( entryData, field.id ) ) {
				return;
			}

			// RP-018: la bozza salva il gruppo come lista di righe, come una risposta.
			if ( 'repeater' === field.type ) {
				LFF.FormState.applyRows( controller, field, entryData[ field.id ] );
				return;
			}

			LFF.FormState.setFieldValue( controller.form, field, entryData[ field.id ] );
		} );
	}

	/**
	 * @param {Object} controller Istanza `Controller`.
	 * @return {void}
	 */
	function injectButton( controller ) {
		if ( ! controller.navEl || ! controller.submitButton ) {
			return;
		}

		var button = document.createElement( 'button' );
		button.type = 'button';
		// Non condivide la classe base `.logicoo-form-button` (a differenza di Avanti/Indietro/Invia):
		// stesso principio già seguito da `.logicoo-form-signature-clear` — pulsante secondario
		// interamente indipendente, con proprie impostazioni globali dedicate (`docs/ARCHITECTURE.md` §19.9),
		// mai condizionato dalle impostazioni "Pulsanti di navigazione".
		button.className = 'logicoo-form-button--save-continue';
		button.textContent = i18n.saveContinueButton || 'Save and continue later';
		button.addEventListener( 'click', function () {
			openDialog( controller );
		} );

		// Prima di "Avanti" se esiste (form multi-pagina, `setupWizard()` già
		// eseguito da `Controller.prototype.init()` a questo punto — vedi
		// `form-core.js`), altrimenti prima di "Invia" (form a pagina singola,
		// nessun "Avanti"/"Indietro" mai creato). **Mai** prima di "Indietro":
		// deve restare l'ultimo elemento della barra di navigazione dopo di
		// esso, non il primo — vedi il commento in
		// `form-core.js::Controller.prototype.init()`.
		controller.navEl.insertBefore( button, controller.nextButton || controller.submitButton );
	}

	/**
	 * Costruisce (una sola volta per controller) l'overlay con un singolo
	 * campo email + conferma/annulla — markup iniettato via DOM, mai
	 * `innerHTML` su testo esterno (nessun testo esterno qui: solo stringhe
	 * i18n già tradotte lato server).
	 *
	 * @param {Object} controller Istanza `Controller`.
	 * @return {HTMLElement} Il backdrop (nascosto di default).
	 */
	function buildDialog( controller ) {
		var backdrop = document.createElement( 'div' );
		backdrop.className = 'logicoo-form-save-continue-backdrop';
		backdrop.hidden = true;

		var dialog = document.createElement( 'div' );
		dialog.className = 'logicoo-form-save-continue-dialog';
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );

		var title = document.createElement( 'h3' );
		title.textContent = i18n.saveContinueDialogTitle || 'Continue later';

		var hint = document.createElement( 'p' );
		hint.textContent = i18n.saveContinueDialogHint || '';

		var label = document.createElement( 'label' );
		var inputId = 'logicoo-form-save-continue-email-' + controller.root.getAttribute( 'data-form-id' );
		label.setAttribute( 'for', inputId );
		label.textContent = i18n.saveContinueEmailLabel || 'Your email address';

		var input = document.createElement( 'input' );
		input.type = 'email';
		input.id = inputId;
		input.required = true;
		input.autocomplete = 'email';

		var errorEl = document.createElement( 'div' );
		errorEl.className = 'logicoo-form-save-continue-error';
		errorEl.id = inputId + '-error';
		errorEl.hidden = true;

		var actions = document.createElement( 'div' );
		actions.className = 'logicoo-form-save-continue-actions';

		var cancelButton = document.createElement( 'button' );
		cancelButton.type = 'button';
		cancelButton.className = 'logicoo-form-button logicoo-form-button--save-continue-cancel';
		cancelButton.textContent = i18n.saveContinueCancel || 'Cancel';
		cancelButton.addEventListener( 'click', function () {
			closeDialog( backdrop );
		} );

		var confirmButton = document.createElement( 'button' );
		confirmButton.type = 'button';
		confirmButton.className = 'logicoo-form-button logicoo-form-button--save-continue-confirm';
		confirmButton.textContent = i18n.saveContinueConfirm || 'Send the link';
		confirmButton.addEventListener( 'click', function () {
			handleConfirm( controller, input, errorEl, confirmButton, backdrop );
		} );

		actions.appendChild( cancelButton );
		actions.appendChild( confirmButton );

		dialog.appendChild( title );
		dialog.appendChild( hint );
		dialog.appendChild( label );
		dialog.appendChild( input );
		dialog.appendChild( errorEl );
		dialog.appendChild( actions );
		backdrop.appendChild( dialog );

		backdrop.addEventListener( 'click', function ( event ) {
			if ( event.target === backdrop ) {
				closeDialog( backdrop );
			}
		} );

		document.body.appendChild( backdrop );

		return backdrop;
	}

	/**
	 * @param {Object} controller Istanza `Controller`.
	 * @return {void}
	 */
	function openDialog( controller ) {
		if ( ! controller.saveContinueBackdrop ) {
			controller.saveContinueBackdrop = buildDialog( controller );
		}

		controller.saveContinueBackdrop.hidden = false;
		controller.saveContinueBackdrop.querySelector( 'input[type="email"]' ).focus();
	}

	/**
	 * @param {HTMLElement} backdrop Backdrop dell'overlay.
	 * @return {void}
	 */
	function closeDialog( backdrop ) {
		backdrop.hidden = true;
	}

	/**
	 * @param {Object}      controller     Istanza `Controller`.
	 * @param {HTMLElement} input          Campo email dell'overlay.
	 * @param {HTMLElement} errorEl        Contenitore per un errore inline nell'overlay stesso.
	 * @param {HTMLElement} confirmButton  Pulsante di conferma (disattivato durante l'invio).
	 * @param {HTMLElement} backdrop       Backdrop dell'overlay.
	 * @param {boolean} [retried]      `true` se è già il secondo tentativo dopo un rinnovo dei nonce.
	 * @return {void}
	 */
	function handleConfirm( controller, input, errorEl, confirmButton, backdrop, retried ) {
		// VE-001 — nessun fumetto nativo: il testo del catalogo del form sotto il campo, nella riga d'errore dell'overlay.
		if ( ! input.validity.valid ) {
			errorEl.textContent = controller.formText( 'save_email' ) || i18n.errorDefault || 'An error occurred. Please check your details and try again.';
			errorEl.hidden = false;
			input.setAttribute( 'aria-invalid', 'true' );
			input.setAttribute( 'aria-describedby', errorEl.id );
			input.focus();
			return;
		}

		input.removeAttribute( 'aria-invalid' );
		input.removeAttribute( 'aria-describedby' );

		if ( ! data || ! data.ajaxUrl || ! data.saveContinueAction || 'undefined' === typeof window.FormData || 'undefined' === typeof window.fetch ) {
			errorEl.textContent = i18n.networkError || 'Unable to reach the server. Please try again later.';
			errorEl.hidden = false;
			return;
		}

		errorEl.hidden = true;
		confirmButton.disabled = true;
		confirmButton.textContent = i18n.saveContinueSending || 'Submitting…';

		var formData = new FormData( controller.form );
		formData.set( 'action', data.saveContinueAction );
		formData.set( 'logicoo_form_resume_email', input.value.trim() );
		formData.set( 'logicoo_form_page_index', String( controller.currentPageIndex ) );

		fetch( data.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				confirmButton.disabled = false;
				confirmButton.textContent = i18n.saveContinueConfirm || 'Send the link';

				if ( json && json.success ) {
					closeDialog( backdrop );
					input.value = '';
					// QC-016: bozza salvata (per esempio la pausa del timer di un quiz).
					controller.emit( 'draft-saved', {} );

					var successContainer = document.createElement( 'div' );
					successContainer.textContent = ( json.data && json.data.message ) || i18n.saveContinueSuccess || 'Progressi salvati.';
					controller.showAjaxNotice( successContainer, 'success' );

					return;
				}

				if ( ! retried && json && json.data && 'invalid_nonce' === json.data.code ) {
					controller.refreshNonces().then( function ( refreshed ) {
						if ( refreshed ) {
							handleConfirm( controller, input, errorEl, confirmButton, backdrop, true );
						} else {
							errorEl.textContent = String( json.data.errors[ 0 ] );
							errorEl.hidden = false;
						}
					} );

					return;
				}

				var messages = ( json && json.data && json.data.errors ) || [];
				errorEl.textContent = messages.length ? String( messages[ 0 ] ) : ( i18n.errorDefault || 'An error occurred.' );
				errorEl.hidden = false;
			} )
			.catch( function () {
				confirmButton.disabled = false;
				confirmButton.textContent = i18n.saveContinueConfirm || 'Send the link';
				errorEl.textContent = i18n.networkError || 'Unable to reach the server. Please try again later.';
				errorEl.hidden = false;
			} );
	}

	/**
	 * Chiamato da `Controller.prototype.init()` **dopo** `setupWizard()` (se
	 * multi-pagina — `injectButton()` deve trovare "Indietro"/"Avanti" già
	 * creati per posizionarsi correttamente, vedi il commento lì) ma prima di
	 * `applyConditions()`/`applyCalculations()`: inserisce il pulsante (se
	 * attivo) e prefilla i valori salvati (se un link di ripresa valido è
	 * presente). Il posizionamento sulla pagina salvata (`goToResumedPage()`)
	 * richiede lo stesso prerequisito (pagine già nascoste da `setupWizard()`),
	 * chiamato subito dopo questo dallo stesso punto in `form-core.js`.
	 *
	 * @param {Object} controller Istanza `Controller`.
	 * @return {void}
	 */
	function init( controller ) {
		stripResumeToken();

		if ( '1' !== controller.root.getAttribute( 'data-save-continue-enabled' ) ) {
			return;
		}

		injectButton( controller );

		var resumeConfig = parseResumeConfig( controller.root );

		if ( ! resumeConfig ) {
			return;
		}

		prefillFields( controller, resumeConfig.entryData || {} );
		// QC-016: form riaperto da un link di ripresa; arriva prima di `logicoo-form:ready`.
		controller.emit( 'draft-resumed', {} );
		controller.saveContinueResumePageIndex = 'number' === typeof resumeConfig.pageIndex ? resumeConfig.pageIndex : 0;
	}

	/**
	 * Chiamato da `Controller.prototype.init()` subito **dopo**
	 * `setupWizard()` (che nasconde tutte le pagine tranne la prima) ma
	 * ancora prima di `applyConditions()`/`applyCalculations()`: posiziona il
	 * wizard sulla pagina salvata invece che sulla prima. Nessun effetto per
	 * un formulario a pagina singola o senza un link di ripresa risolto.
	 *
	 * @param {Object} controller Istanza `Controller`.
	 * @return {void}
	 */
	function goToResumedPage( controller ) {
		// PC-007 — una pagina salvata che ora è nascosta porta alla visibile più vicina.
		if ( controller.saveContinueResumePageIndex ) {
			controller.goToNearestVisible( controller.saveContinueResumePageIndex );
		}
	}

	LFF.SaveContinue = {
		init: init,
		goToResumedPage: goToResumedPage
	};
} )( window.LogicooFormFrontend, window.LogicooFormFrontendData );
