/**
 * Formulario frontend — stato dei valori di un form (AP-010, `docs/ARCHITECTURE.md` §29.6).
 *
 * Unico punto che scrive valori nei controlli di un form: lo usano il prefill di "Salva e continua"
 * (`save-continue.js`) e il ripristino pubblico `LogicooFormFrontend.restoreState()` (`form-core.js`). La
 * fotografia legge i valori con `LFF.Validation.collectValues()`, nello stesso formato che `setFieldValue()` accetta.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	/**
	 * Versione del formato della fotografia.
	 */
	var STATE_VERSION = 1;

	/**
	 * Tipi senza un valore da fotografare: file (si riselezionano), firma (canvas; solo con `{ signature: true }`,
	 * AP-016), contenuti statici e totali (ricalcolati).
	 */
	var SKIPPED_TYPES = [ 'file', 'signature', 'section', 'html', 'total', 'total_quantity' ];

	/**
	 * Vero se il campo non si fotografa: un tipo di `SKIPPED_TYPES` o un valore sensibile (UR-C1, `sensitive` nella
	 * configurazione del campo: una password di un addon non entra mai nello stato né nella bozza).
	 *
	 * @param {Object} field Voce di configurazione.
	 * @return {boolean}
	 */
	function isSkipped( field ) {
		return -1 !== SKIPPED_TYPES.indexOf( field.type ) || true === field.sensitive;
	}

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
	 * bozza (A-02, `SaveContinue\SaveProgressHandler`). Il ripristino di una
	 * firma (AP-016) passa da `LFF.SignatureField.restore()` in `apply()`,
	 * che la disegna nel canvas.
	 *
	 * @param {HTMLFormElement} form  Elemento form.
	 * @param {Object}          field Voce di configurazione (`id`/`type`/`sub`).
	 * @param {*}               value Valore salvato per questo campo.
	 * @return {void}
	 */
	function setFieldValue( form, field, value ) {
		if ( 'file' === field.type || 'section' === field.type || 'html' === field.type || 'signature' === field.type || true === field.sensitive ) {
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
			// La bozza di "Salva e continua" conserva i numeri come numeri (Valutazione, Quantità): i controlli hanno
			// valori stringa, quindi si confronta sempre come stringa.
			var values = ( Array.isArray( value ) ? value : ( null == value || '' === value ? [] : [ value ] ) ).map( String );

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
				radio.checked = radio.value === String( value );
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
	 * @param {Object} controller Istanza `Controller` (`form-core.js`).
	 * @param {Object} [options]  `{ signature: true }` aggiunge le firme tracciate (AP-016); "Salva e continua" non lo usa.
	 * @return {Object} `{ v, formId, page, values }`.
	 */
	function capture( controller, options ) {
		var all = LFF.Validation.collectValues( controller.form, controller.fieldConfigs );
		var values = {};
		var withSignature = !! ( options && true === options.signature && LFF.SignatureField );

		if ( withSignature ) {
			// Stessa scrittura che fa ogni invio: il campo nascosto riceve la firma attuale del canvas.
			LFF.SignatureField.sync( controller.root );
		}

		controller.fieldConfigs.forEach( function ( field ) {
			// RP-018: un gruppo si fotografa come lista di righe `{ id_figlio: valore }`, in ordine; i suoi campi virtuali
			// (`C__r{k}`, chiavi che cambiano a ogni caricamento) non entrano da soli.
			if ( field._lf_parent ) {
				return;
			}

			if ( 'repeater' === field.type ) {
				values[ field.id ] = captureRows( controller, field, all, withSignature );
				return;
			}

			if ( withSignature && 'signature' === field.type ) {
				var input = controller.form.querySelector( '[name="field_' + fieldNameId( field.id ) + '"]' );

				if ( input && input.value ) {
					values[ field.id ] = input.value;
				}
				return;
			}

			if ( ! isSkipped( field ) && Object.prototype.hasOwnProperty.call( all, field.id ) ) {
				values[ field.id ] = all[ field.id ];
			}
		} );

		return {
			v: STATE_VERSION,
			formId: String( controller.root.getAttribute( 'data-form-id' ) || '' ),
			page: controller.currentPageIndex || 0,
			values: values
		};
	}

	/**
	 * Riscrive i valori di una fotografia (stesso form, stessa versione). Non ricalcola condizioni e calcoli né
	 * cambia pagina: lo fa il chiamante (`form-core.js`).
	 *
	 * @param {Object} controller Istanza `Controller`.
	 * @param {Object} state      Fotografia di `capture()`.
	 * @return {Object|null} `{ restored: string[], skipped: string[] }`, `null` se la fotografia non vale per questo form.
	 */
	function apply( controller, state ) {
		if ( ! state || 'object' !== typeof state || STATE_VERSION !== state.v || String( state.formId ) !== String( controller.root.getAttribute( 'data-form-id' ) || '' ) || ! state.values || 'object' !== typeof state.values ) {
			return null;
		}

		var result = { restored: [], skipped: [] };

		// Copia: ripristinare un gruppo cambia le righe e quindi `controller.fieldConfigs`.
		controller.fieldConfigs.slice().forEach( function ( field ) {
			if ( field._lf_parent || ! Object.prototype.hasOwnProperty.call( state.values, field.id ) ) {
				return;
			}

			if ( 'repeater' === field.type ) {
				result[ applyRows( controller, field, state.values[ field.id ] ) ? 'restored' : 'skipped' ].push( field.id );
				return;
			}

			if ( 'signature' === field.type ) {
				// AP-016: solo una firma valida e un'area di disegno avviata; altrimenti resta vuota.
				var restored = !! ( LFF.SignatureField && LFF.SignatureField.restore( controller.root, field.id, state.values[ field.id ] ) );

				result[ restored ? 'restored' : 'skipped' ].push( field.id );
				return;
			}

			if ( isSkipped( field ) ) {
				result.skipped.push( field.id );
				return;
			}

			setFieldValue( controller.form, field, state.values[ field.id ] );
			result.restored.push( field.id );
		} );

		return result;
	}

	/**
	 * Righe di un gruppo nella forma a righe (RP-018): per ogni riga mostrata, in ordine, `{ id_figlio: valore }` dei
	 * figli con un valore da fotografare (la firma solo con `{ signature: true }`).
	 *
	 * @param {Object}  controller    Istanza `Controller`.
	 * @param {Object}  group         Configurazione del gruppo.
	 * @param {Object}  all           Valori di `collectValues()` (forma espansa).
	 * @param {boolean} withSignature Se fotografare anche le firme.
	 * @return {Object[]}
	 */
	function captureRows( controller, group, all, withSignature ) {
		var rows = [];

		controller.fieldConfigs.forEach( function ( field ) {
			if ( field._lf_parent !== group.id ) {
				return;
			}

			var index = ( parseInt( field._lf_position, 10 ) || 1 ) - 1;

			rows[ index ] = rows[ index ] || {};

			if ( 'signature' === field.type ) {
				var input = withSignature ? controller.form.querySelector( '[name="field_' + fieldNameId( field.id ) + '"]' ) : null;

				if ( input && input.value ) {
					rows[ index ][ field._lf_child ] = input.value;
				}
				return;
			}

			if ( ! isSkipped( field ) && Object.prototype.hasOwnProperty.call( all, field.id ) ) {
				rows[ index ][ field._lf_child ] = all[ field.id ];
			}
		} );

		for ( var i = 0; i < rows.length; i++ ) {
			rows[ i ] = rows[ i ] || {};
		}

		return rows;
	}

	/**
	 * Ripristina le righe di un gruppo (RP-018): stesso numero di righe (entro minimo e massimo), poi i valori di ogni
	 * riga nei suoi campi. Usata da `apply()` e dal prefill di "Salva e continua", che riceve la stessa forma salvata.
	 *
	 * @param {Object} controller Istanza `Controller`.
	 * @param {Object} group      Configurazione del gruppo.
	 * @param {*}      rows       Lista di righe `{ id_figlio: valore }`.
	 * @return {boolean} Se il gruppo è stato ripristinato.
	 */
	function applyRows( controller, group, rows ) {
		if ( ! Array.isArray( rows ) || ! LFF.Repeater || 'function' !== typeof LFF.Repeater.setRowCount ) {
			return false;
		}

		var keys = LFF.Repeater.setRowCount( controller, group.id, rows.length );

		if ( ! keys ) {
			return false;
		}

		keys.forEach( function ( key, index ) {
			var row = rows[ index ];

			if ( ! row || 'object' !== typeof row ) {
				return;
			}

			Object.keys( row ).forEach( function ( childId ) {
				var field = controller.fieldsById[ childId + '__r' + key ];

				if ( ! field || field._lf_parent !== group.id ) {
					return;
				}

				if ( 'signature' === field.type ) {
					if ( LFF.SignatureField ) {
						LFF.SignatureField.restore( controller.root, field.id, row[ childId ] );
					}
					return;
				}

				if ( ! isSkipped( field ) ) {
					setFieldValue( controller.form, field, row[ childId ] );
				}
			} );
		} );

		return true;
	}

	LFF.FormState = {
		VERSION: STATE_VERSION,
		setFieldValue: setFieldValue,
		applyRows: applyRows,
		capture: capture,
		apply: apply
	};
} )( window.LogicooFormFrontend );
