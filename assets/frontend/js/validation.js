/**
 * Formulario frontend — lettura valori dal DOM e validazione client per pagina.
 *
 * **Messaggi nativi** (docs/UX-SPECIFICATION.md §5.2): i messaggi di errore di validazione
 * client restano quelli **nativi del browser** (`reportValidity()`), non un
 * pattern di errore inline custom — più accessibile e testato di un
 * componente scritto da zero, con meno codice da mantenere; la validazione
 * server (`Validation\ServerValidationPipeline`) resta comunque sempre
 * autorevole, questa è solo una comodità per l'utente prima
 * dell'invio.
 *
 * I campi resi invisibili dalla logica condizionale (`conditions.js`, tramite
 * l'attributo `hidden` sul wrapper `[data-logicoo-form-field]`) sono
 * automaticamente esclusi dalla constraint validation nativa del browser
 * (specifica HTML: un controllo non renderizzato non è candidato alla
 * validazione) — stessa parità di comportamento di
 * `Validation\ServerValidationPipeline`, senza bisogno di duplicare
 * qui la logica di visibilità.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	/**
	 * Gli id di campo sono già vincolati server-side a `[a-zA-Z0-9_-]{1,64}`
	 * (`Form\FormStructure::is_valid_field_id()`, che scarta silenziosamente
	 * qualunque campo con un id fuori da questo formato) — nessun carattere
	 * speciale per un selettore CSS può arrivare fin qui, quindi l'id è
	 * usabile direttamente in un selettore `[name="field_ID"]` senza escaping.
	 * L'attributo `name` reale è però sempre minuscolo (`Fields\AbstractField::field_name()`
	 * applica `sanitize_key()`, che minuscolizza) mentre l'id di configurazione
	 * incorporato in JSON (`FormRenderer::render_field_config()`) mantiene il
	 * maiuscolo/minuscolo originale (usato anche per l'attributo
	 * `data-logicoo-form-field`, non minuscolizzato) — `fieldNameId()`
	 * replica la stessa trasformazione solo per i selettori `[name=...]`.
	 *
	 * @param {string} id Id di campo/sotto-campo, come in `FormRenderer::render_field_config()`.
	 * @return {string}
	 */
	function fieldNameId( id ) {
		return String( id || '' ).toLowerCase();
	}

	/**
	 * @param {HTMLFormElement} form  Elemento form.
	 * @param {Object}          field Voce di configurazione (`id`/`type`/`sub`).
	 * @return {string|string[]|Object}
	 */
	function getFieldValue( form, field ) {
		if ( 'file' === field.type || 'section' === field.type || 'html' === field.type ) {
			return '';
		}

		// RP — nella forma espansa il valore di un gruppo è il numero di righe, vuoto se nessuna
		// (`Form\RepeaterExpander::expand()`).
		if ( 'repeater' === field.type ) {
			var rowsEl = form.querySelector( '[name="lf_rows_' + fieldNameId( field.id ) + '"]' );
			var count  = rowsEl && LFF.RepeaterExpand ? LFF.RepeaterExpand.parseRowKeys( rowsEl.value ).length : 0;

			return count > 0 ? String( count ) : '';
		}

		if ( 'text2col' === field.type ) {
			var subValues = {};

			( field.sub || [] ).forEach( function ( sub ) {
				if ( ! sub.id ) {
					return;
				}

				var subEl = form.querySelector( '[name="field_' + fieldNameId( sub.id ) + '"]' );

				subValues[ sub.id ] = subEl ? subEl.value : '';
			} );

			return subValues;
		}

		// Campo telefono con prefisso (LF-014): stessa combinazione
		// "{prefisso} {numero}" usata server-side (`SubmissionRequest::value_for_field()`)
		// e dal riepilogo (`summary.js`) — così una condizione basata su
		// questo campo vede lo stesso valore che verrà realmente inviato.
		if ( 'tel' === field.type ) {
			var telNumberEl = form.querySelector( '[name="field_' + fieldNameId( field.id ) + '"]' );
			var telNumber   = telNumberEl ? telNumberEl.value.trim() : '';

			if ( '' === telNumber ) {
				return '';
			}

			var telPrefixEl = form.querySelector( '[name="field_' + fieldNameId( field.id ) + '_prefix"]' );

			return telPrefixEl ? ( telPrefixEl.value.trim() + ' ' + telNumber ).trim() : telNumber;
		}

		// Campo Ora (LF-015): stesso principio di `tel` sopra.
		if ( 'time' === field.type ) {
			var timeName  = 'field_' + fieldNameId( field.id );
			var hourEl    = form.querySelector( '[name="' + timeName + '_hour"]' );
			var hourVal   = hourEl ? hourEl.value.trim() : '';

			if ( '' === hourVal ) {
				return '';
			}

			var minuteEl  = form.querySelector( '[name="' + timeName + '_minute"]' );
			var minuteVal = minuteEl ? minuteEl.value.trim() : '0';
			var timePad   = ( '0' + hourVal ).slice( -2 ) + ':' + ( '0' + minuteVal ).slice( -2 );
			var periodEl  = form.querySelector( '[name="' + timeName + '_period"]' );

			return periodEl ? timePad + ' ' + periodEl.value.trim() : timePad;
		}

		var arrayEls = form.querySelectorAll( '[name="field_' + fieldNameId( field.id ) + '[]"]' );

		if ( arrayEls.length ) {
			var values = [];

			arrayEls.forEach( function ( el ) {
				if ( 'checkbox' === el.type || 'radio' === el.type ) {
					if ( el.checked ) {
						values.push( el.value );
					}
				} else if ( el.options && el.multiple ) {
					Array.prototype.forEach.call( el.selectedOptions || [], function ( option ) {
						values.push( option.value );
					} );
				} else {
					values.push( el.value );
				}
			} );

			return values;
		}

		var single = form.querySelector( '[name="field_' + fieldNameId( field.id ) + '"]' );

		if ( ! single ) {
			return '';
		}

		if ( 'radio' === single.type ) {
			var checked = form.querySelector( '[name="field_' + fieldNameId( field.id ) + '"]:checked' );

			return checked ? checked.value : '';
		}

		return single.value;
	}

	/**
	 * Legge il valore corrente di ogni campo dal DOM, nella stessa forma
	 * attesa da `conditions.js` (equivalente client di
	 * `Validation\ServerValidationPipeline::collect_submitted_values()`).
	 *
	 * @param {HTMLFormElement} form         Elemento form.
	 * @param {Object[]}        fieldConfigs Configurazione dei campi (`FormRenderer::render_field_config()`).
	 * @return {Object}
	 */
	function collectValues( form, fieldConfigs ) {
		var values = {};

		// RP-019 — configurazione di base (`data-lf-fields`, come la legge un addon): i gruppi si espandono con le righe
		// presenti nella pagina, così i valori arrivano nella stessa forma espansa che usa il form.
		if ( LFF.RepeaterExpand && LFF.RepeaterExpand.needsExpansion( fieldConfigs ) ) {
			var rowsByGroup = {};

			fieldConfigs.forEach( function ( field ) {
				if ( 'repeater' === field.type ) {
					var rowsEl = form.querySelector( '[name="lf_rows_' + fieldNameId( field.id ) + '"]' );

					rowsByGroup[ field.id ] = rowsEl ? LFF.RepeaterExpand.parseRowKeys( rowsEl.value ) : [];
				}
			} );

			fieldConfigs = LFF.RepeaterExpand.expand( fieldConfigs, rowsByGroup );
		}

		fieldConfigs.forEach( function ( field ) {
			values[ field.id ] = getFieldValue( form, field );
		} );

		return values;
	}

	/**
	 * Valida (nativamente) tutti i controlli non nascosti dentro un elemento
	 * (tipicamente una `.logicoo-form-page`): se il primo controllo non
	 * valido trovato non è nascosto, mostra il messaggio nativo del browser
	 * e restituisce `false`.
	 *
	 * Aggiunge anche `logicoo-form-was-validated` all'elemento validato
	 * (la pagina su "Avanti", il form intero all'invio) al primo tentativo
	 * (fallito o riuscito) — solo per attivare lo stile CSS del bordo rosso su
	 * `:invalid` (`base.css`), mai prima che l'utente abbia provato ad
	 * avanzare/inviare **quella** pagina: senza questa classe, ogni campo
	 * obbligatorio ancora vuoto risulterebbe rosso fin dal caricamento; messa
	 * sul form, le pagine successive arriverebbero già in rosso dopo il primo
	 * "Avanti" riuscito.
	 *
	 * @param {HTMLElement} scopeEl Elemento contenitore da validare.
	 * @return {boolean}
	 */
	function validateScope( scopeEl ) {
		scopeEl.classList.add( 'logicoo-form-was-validated' );

		Array.prototype.forEach.call( scopeEl.querySelectorAll( '[data-lf-required-choice]' ), syncRequiredChoice );

		var controls = scopeEl.querySelectorAll( 'input, select, textarea' );

		for ( var i = 0; i < controls.length; i++ ) {
			var control = controls[ i ];
			var wrapper = control.closest( '[data-logicoo-form-field]' );

			if ( wrapper && wrapper.hidden ) {
				continue;
			}

			if ( ! control.checkValidity() ) {
				control.reportValidity();

				return false;
			}
		}

		return true;
	}

	/**
	 * Traccia CK — Casella di controllo obbligatoria a più opzioni
	 * (`Fields\CheckboxField`): nessuna casella porta `required`, perché per
	 * il browser una checkbox `required` deve essere spuntata essa stessa. Il
	 * contenitore `[data-lf-required-choice]` chiede invece "almeno una": se
	 * nessuna casella è spuntata, la prima riceve il messaggio del form con
	 * `setCustomValidity()`, così il ciclo di `validateScope()` la trova non
	 * valida e mostra il fumetto nativo; altrimenti il messaggio si toglie. Un
	 * gruppo in un campo nascosto dalle condizioni viene solo ripulito.
	 *
	 * @param {HTMLElement} groupEl Contenitore `.logicoo-form-choice-group`.
	 * @return {void}
	 */
	function syncRequiredChoice( groupEl ) {
		var boxes = groupEl.querySelectorAll( 'input[type="checkbox"]' );

		if ( ! boxes.length ) {
			return;
		}

		var wrapper = groupEl.closest( '[data-logicoo-form-field]' );
		var message = '';

		if ( ! ( wrapper && wrapper.hidden ) && ! Array.prototype.some.call( boxes, function ( box ) {
			return box.checked;
		} ) ) {
			var i18n = ( window.LogicooFormFrontendData && window.LogicooFormFrontendData.i18n ) || {};

			message = i18n.checkboxRequired || 'Please select at least one option.';
		}

		boxes[ 0 ].setCustomValidity( message );
	}

	// Una casella cambiata ricalcola subito il suo gruppo: nessuna resta "non
	// valida" dopo la scelta (vale anche per le righe aggiunte dopo il caricamento).
	if ( 'undefined' !== typeof document && document.addEventListener ) {
		document.addEventListener( 'change', function ( event ) {
			var target = event.target;
			var group  = target && 'checkbox' === target.type && target.closest ? target.closest( '[data-lf-required-choice]' ) : null;

			if ( group ) {
				syncRequiredChoice( group );
			}
		} );
	}

	LFF.Validation = {
		getFieldValue: getFieldValue,
		collectValues: collectValues,
		validateScope: validateScope,
		syncRequiredChoice: syncRequiredChoice
	};
} )( window.LogicooFormFrontend );
