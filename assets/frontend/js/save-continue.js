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
	 * Stessa trasformazione di `fieldNameId()` in `validation.js`, duplicata
	 * apposta: un solo statement non giustifica un'utility condivisa.
	 *
	 * @param {string} id Id di campo/sotto-campo.
	 * @return {string}
	 */
	function fieldNameId( id ) {
		return String( id || '' ).toLowerCase();
	}

	/**
	 * @param {HTMLElement} el Elemento su cui simulare un'interazione utente.
	 * @return {void}
	 */
	function dispatchChange( el ) {
		el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/**
	 * Scrive un valore salvato nel controllo DOM corrispondente — inverso di
	 * `LFF.Validation.getFieldValue()` (`validation.js`), stessa convenzione
	 * di nomi (`field_{id}`/`field_{id}[]`, sotto-campi per `text2col`,
	 * combinazione prefisso+numero per `tel`, ore/minuti/periodo per `time`).
	 * Dopo la scrittura, simula un evento `input`/`change` reale così ogni
	 * modulo di enhancement che mantiene un proprio stato visivo derivato
	 * (es. l'`<output>` dello slider Valutazione) si aggiorna esattamente
	 * come farebbe per un'interazione utente vera.
	 *
	 * **Limite noto dichiarato**: il campo "Firma digitale" non viene
	 * prefillato — l'area di disegno è un `<canvas>`, non un controllo di
	 * form nativo, e `Controller.prototype.onSubmit()` sovrascrive comunque
	 * il proprio hidden input col contenuto reale del canvas
	 * (`SignatureField.sync()`) prima di ogni invio: un valore prefillato qui
	 * verrebbe silenziosamente perso al primo invio successivo se il
	 * visitatore non ridisegna la firma. La firma non entra nemmeno nella
	 * bozza (A-02, `SaveContinue\SaveProgressHandler`).
	 *
	 * @param {HTMLFormElement} form  Elemento form.
	 * @param {Object}          field Voce di configurazione (`id`/`type`/`sub`).
	 * @param {*}               value Valore salvato per questo campo.
	 * @return {void}
	 */
	function setFieldValue( form, field, value ) {
		if ( 'file' === field.type || 'section' === field.type || 'html' === field.type || 'signature' === field.type ) {
			return;
		}

		if ( 'text2col' === field.type ) {
			var subValues = ( value && 'object' === typeof value ) ? value : {};

			( field.sub || [] ).forEach( function ( sub ) {
				if ( ! sub.id ) {
					return;
				}

				var subEl = form.querySelector( '[name="field_' + fieldNameId( sub.id ) + '"]' );

				if ( subEl ) {
					subEl.value = subValues[ sub.id ] || '';
					dispatchChange( subEl );
				}
			} );

			return;
		}

		// Campo telefono con prefisso (LF-014): stesso formato combinato
		// "{prefisso} {numero}" già letto da `SubmissionRequest::value_for_field()`
		// e da `getFieldValue()` in `validation.js` — separato di nuovo qui.
		if ( 'tel' === field.type ) {
			var telStr      = String( value || '' ).trim();
			var telNumberEl = form.querySelector( '[name="field_' + fieldNameId( field.id ) + '"]' );
			var telPrefixEl = form.querySelector( '[name="field_' + fieldNameId( field.id ) + '_prefix"]' );
			var spaceIndex  = telStr.indexOf( ' ' );

			if ( telPrefixEl && spaceIndex > -1 ) {
				telPrefixEl.value = telStr.slice( 0, spaceIndex );
				dispatchChange( telPrefixEl );
				telStr = telStr.slice( spaceIndex + 1 );
			}

			if ( telNumberEl ) {
				telNumberEl.value = telStr;
				dispatchChange( telNumberEl );
			}

			return;
		}

		// Campo Ora (LF-015): "HH:MM" o "HH:MM AM/PM", stesso formato
		// combinato già letto da `getFieldValue()` in `validation.js`.
		if ( 'time' === field.type ) {
			var timeMatch = String( value || '' ).trim().match( /^(\d{1,2}):(\d{2})(?:\s+(AM|PM))?$/i );

			if ( ! timeMatch ) {
				return;
			}

			var timeName = 'field_' + fieldNameId( field.id );
			var hourEl   = form.querySelector( '[name="' + timeName + '_hour"]' );
			var minuteEl = form.querySelector( '[name="' + timeName + '_minute"]' );
			var periodEl = form.querySelector( '[name="' + timeName + '_period"]' );

			if ( hourEl ) {
				hourEl.value = timeMatch[ 1 ];
				dispatchChange( hourEl );
			}

			if ( minuteEl ) {
				minuteEl.value = timeMatch[ 2 ];
				dispatchChange( minuteEl );
			}

			if ( periodEl && timeMatch[ 3 ] ) {
				periodEl.value = timeMatch[ 3 ].toUpperCase();
				dispatchChange( periodEl );
			}

			return;
		}

		var arrayEls = form.querySelectorAll( '[name="field_' + fieldNameId( field.id ) + '[]"]' );

		if ( arrayEls.length ) {
			var values = Array.isArray( value ) ? value : ( value ? [ value ] : [] );

			arrayEls.forEach( function ( el ) {
				if ( 'checkbox' === el.type || 'radio' === el.type ) {
					el.checked = values.indexOf( el.value ) > -1;
				} else if ( el.options && el.multiple ) {
					Array.prototype.forEach.call( el.options, function ( option ) {
						option.selected = values.indexOf( option.value ) > -1;
					} );
				} else {
					el.value = values.length ? values[ 0 ] : '';
				}

				dispatchChange( el );
			} );

			return;
		}

		var single = form.querySelector( '[name="field_' + fieldNameId( field.id ) + '"]' );

		if ( ! single ) {
			return;
		}

		if ( 'radio' === single.type ) {
			form.querySelectorAll( '[name="field_' + fieldNameId( field.id ) + '"]' ).forEach( function ( radio ) {
				radio.checked = radio.value === value;
			} );
			dispatchChange( single );
			return;
		}

		if ( 'checkbox' === single.type ) {
			single.checked = '1' === String( value );
			dispatchChange( single );
			return;
		}

		single.value = null == value ? '' : value;
		dispatchChange( single );
	}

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
		controller.fieldConfigs.forEach( function ( field ) {
			if ( ! Object.prototype.hasOwnProperty.call( entryData, field.id ) ) {
				return;
			}

			setFieldValue( controller.form, field, entryData[ field.id ] );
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
		if ( ! input.checkValidity() ) {
			input.reportValidity();
			return;
		}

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
		if ( controller.pages.length > 1 && controller.saveContinueResumePageIndex ) {
			controller.goTo( controller.saveContinueResumePageIndex );
		}
	}

	LFF.SaveContinue = {
		init: init,
		goToResumedPage: goToResumedPage
	};
} )( window.LogicooFormFrontend, window.LogicooFormFrontendData );
