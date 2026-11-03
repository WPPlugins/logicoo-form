/**
 * Meta box "Notifiche Email" — repeater interamente client-side.
 *
 * Stesso approccio pragmatico di `assets/admin/js/builder/*`:
 * stato in memoria sincronizzato in un `<textarea hidden>` ad ogni modifica,
 * salvato con il normale invio del form di modifica post di WordPress —
 * nessun meccanismo AJAX separato, nessuna dipendenza dal namespace
 * `window.LogicooFormBuilder` (modulo autonomo, i due meta box sono
 * indipendenti e possono evolvere separatamente).
 *
 * Nota sugli eventi: usa sempre `change` (mai `input`) per gli stessi motivi
 * già documentati in `assets/admin/js/builder/conditions.js` — ogni modifica
 * ri-renderizza l'intero elenco leggendo lo stato aggiornato.
 */
window.LogicooFormNotifications = window.LogicooFormNotifications || {};

( function ( LFN, cfg ) {
	'use strict';

	var OPERATORS = [
		[ 'any', 'conditionTypeAny' ],
		[ 'specific', 'conditionTypeSpecific' ],
		[ 'not', 'conditionTypeNot' ],
		[ 'greater', 'conditionTypeGreater' ],
		[ 'gte', 'conditionTypeGte' ],
		[ 'less', 'conditionTypeLess' ]
	];

	// A-03: escape unico dell'admin (`escape.js`, dipendenza dichiarata di questo script).
	var escapeHtml = window.LogicooFormEscape.html;
	var escapeAttr = window.LogicooFormEscape.attr;

	function randomId() {
		return 'notif_' + Math.floor( Math.random() * 99999 );
	}

	function emptyNotification() {
		return {
			id: randomId(),
			to: '',
			cc: '',
			bcc: '',
			reply_to: '',
			subject: '',
			body: '',
			cond_logic: 'and',
			conditions: [],
			attach_pdf: false,
			attach_files: 'auto'
		};
	}

	function normalize( parsed ) {
		if ( ! Array.isArray( parsed ) ) {
			return [];
		}

		return parsed.map( function ( item ) {
			var notification = emptyNotification();

			if ( item && 'object' === typeof item ) {
				notification.id         = 'string' === typeof item.id && item.id ? item.id : notification.id;
				notification.to         = 'string' === typeof item.to ? item.to : '';
				notification.cc         = 'string' === typeof item.cc ? item.cc : '';
				notification.bcc        = 'string' === typeof item.bcc ? item.bcc : '';
				notification.reply_to   = 'string' === typeof item.reply_to ? item.reply_to : '';
				notification.subject    = 'string' === typeof item.subject ? item.subject : '';
				notification.body       = 'string' === typeof item.body ? item.body : '';
				notification.cond_logic = 'or' === item.cond_logic ? 'or' : 'and';
				notification.conditions = Array.isArray( item.conditions ) ? item.conditions : [];
				notification.attach_pdf = true === item.attach_pdf;
				notification.attach_files = -1 !== [ 'auto', 'yes', 'no' ].indexOf( item.attach_files ) ? item.attach_files : 'auto';
			}

			return notification;
		} );
	}

	var State = {
		data: [],
		textareaEl: null,

		init: function () {
			this.textareaEl = document.getElementById( 'logicoo-form-notifications-structure' );

			var raw = this.textareaEl ? this.textareaEl.value : '';
			var parsed = null;

			try {
				parsed = raw ? JSON.parse( raw ) : null;
			} catch ( error ) {
				parsed = null;
			}

			this.data = normalize( parsed );
		},

		sync: function () {
			if ( this.textareaEl ) {
				this.textareaEl.value = JSON.stringify( this.data );
			}
		},

		notify: function () {
			this.sync();
			render();
			// Evento generico, non specifico del builder: qualunque altro modulo sulla
			// stessa schermata (es. il riepilogo conteggi di render.js) può ascoltarlo
			// senza che questo file conosca chi lo consuma.
			document.dispatchEvent( new CustomEvent( 'logicoo-form:notifications-changed' ) );
		},

		add: function () {
			this.data.push( emptyNotification() );
			this.notify();
		},

		remove: function ( id ) {
			this.data = this.data.filter( function ( notification ) {
				return notification.id !== id;
			} );
			this.notify();
		},

		get: function ( id ) {
			return this.data.filter( function ( notification ) {
				return notification.id === id;
			} )[ 0 ] || null;
		},

		update: function ( id, key, value ) {
			var notification = this.get( id );

			if ( ! notification ) {
				return;
			}

			notification[ key ] = value;
			this.notify();
		}
	};

	function fieldOptionsHtml( selectedId ) {
		return ( cfg.fields || [] )
			.map( function ( field ) {
				var selected = field.id === selectedId ? ' selected' : '';
				return '<option value="' + escapeAttr( field.id ) + '"' + selected + '>' + escapeHtml( field.label || field.id ) + '</option>';
			} )
			.join( '' );
	}

	/**
	 * Voci del menu "Reply-To" (RA-001, RA-004, `Admin\Assets::reply_to_options()`): campi di primo livello, poi un
	 * `<optgroup>` per gruppo ripetibile con la riga 1 e tutte le righe di ogni campo Email. Un valore salvato che non è
	 * fra le voci non è selezionato, quindi il menu mostra "— none —".
	 */
	function replyToOptionsHtml( selectedId ) {
		var data = cfg.replyTo || { fields: [], groups: [] };
		var option = function ( item ) {
			var selected = item.id === selectedId ? ' selected' : '';
			return '<option value="' + escapeAttr( item.id ) + '"' + selected + '>' + escapeHtml( item.label || item.id ) + '</option>';
		};

		return ( data.fields || [] ).map( option ).join( '' ) +
			( data.groups || [] ).map( function ( group ) {
				return '<optgroup label="' + escapeAttr( group.label ) + '">' + ( group.options || [] ).map( option ).join( '' ) + '</optgroup>';
			} ).join( '' );
	}

	function renderConditionRow( notification, condition, index ) {
		var operatorsHtml = OPERATORS
			.map( function ( op ) {
				var selected = op[ 0 ] === condition.type ? ' selected' : '';
				return '<option value="' + op[ 0 ] + '"' + selected + '>' + escapeHtml( cfg.i18n[ op[ 1 ] ] ) + '</option>';
			} )
			.join( '' );

		var showValue = 'any' !== condition.type;

		return (
			'<div class="logicoo-form-notification-condition-row" data-condition-index="' + index + '">' +
				'<label>' + escapeHtml( cfg.i18n.conditionTargetLabel ) + '</label>' +
				'<select data-role="condition-target" aria-label="' + escapeAttr( cfg.i18n.conditionTargetLabel ) + '">' + fieldOptionsHtml( condition.target ) + '</select>' +
				'<select data-role="condition-type" aria-label="' + escapeAttr( cfg.i18n.conditionTypeLabel ) + '">' + operatorsHtml + '</select>' +
				( showValue
					? '<input type="text" data-role="condition-value" value="' + escapeAttr( condition.val || '' ) + '" placeholder="' + escapeAttr( cfg.i18n.conditionValuePlaceholder ) + '" aria-label="' + escapeAttr( cfg.i18n.conditionValuePlaceholder ) + '">'
					: '<span></span>' ) +
				'<button type="button" class="button-link-delete" data-role="condition-remove">' + escapeHtml( cfg.i18n.removeCondition ) + '</button>' +
			'</div>'
		);
	}

	function renderConditionsEditor( notification ) {
		var conditions = notification.conditions;

		var logicHtml = conditions.length >= 2
			? (
				'<label class="logicoo-form-notification-radio"><input type="radio" name="lf-notif-logic-' + escapeHtml( notification.id ) + '" value="and" data-role="cond-logic"' +
					( 'or' !== notification.cond_logic ? ' checked' : '' ) + '> ' + escapeHtml( cfg.i18n.conditionsLogicAnd ) + '</label>' +
				'<label class="logicoo-form-notification-radio"><input type="radio" name="lf-notif-logic-' + escapeHtml( notification.id ) + '" value="or" data-role="cond-logic"' +
					( 'or' === notification.cond_logic ? ' checked' : '' ) + '> ' + escapeHtml( cfg.i18n.conditionsLogicOr ) + '</label>'
			)
			: '';

		var rowsHtml = conditions.length
			? conditions.map( function ( condition, index ) {
				return renderConditionRow( notification, condition, index );
			} ).join( '' )
			: '<p class="logicoo-form-notification-hint">' + escapeHtml( cfg.i18n.noConditions ) + '</p>';

		return (
			'<fieldset class="logicoo-form-notification-conditions">' +
				'<legend>' + escapeHtml( cfg.i18n.conditionsTitle ) + '</legend>' +
				logicHtml +
				rowsHtml +
				'<button type="button" class="button" data-role="condition-add">' + escapeHtml( cfg.i18n.addCondition ) + '</button>' +
			'</fieldset>'
		);
	}

	function renderNotification( notification, index ) {
		return (
			'<div class="logicoo-form-notification-card" data-notification-id="' + escapeAttr( notification.id ) + '">' +
				'<div class="logicoo-form-notification-header">' +
					'<h3>' + escapeHtml( cfg.i18n.notificationTitle ) + ' ' + ( index + 1 ) + '</h3>' +
					'<button type="button" class="button-link-delete" data-role="notification-remove" aria-label="' + escapeAttr( cfg.i18n.deleteNotification ) + '">' + escapeHtml( cfg.i18n.deleteNotification ) + '</button>' +
				'</div>' +
				'<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( cfg.i18n.to ) + '</span>' +
					'<input type="text" data-role="to" value="' + escapeAttr( notification.to ) + '">' +
					'<small>' + escapeHtml( cfg.i18n.toHint ) + '</small>' +
				'</label>' +
				// PF-012: stessa sintassi del destinatario, facoltativi.
				'<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( cfg.i18n.cc ) + '</span>' +
					'<input type="text" data-role="cc" value="' + escapeAttr( notification.cc ) + '">' +
					'<small>' + escapeHtml( cfg.i18n.ccBccHint ) + '</small>' +
				'</label>' +
				'<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( cfg.i18n.bcc ) + '</span>' +
					'<input type="text" data-role="bcc" value="' + escapeAttr( notification.bcc ) + '">' +
					'<small>' + escapeHtml( cfg.i18n.ccBccHint ) + '</small>' +
				'</label>' +
				'<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( cfg.i18n.replyTo ) + '</span>' +
					'<select data-role="reply_to"><option value="">' + escapeHtml( cfg.i18n.replyToNone ) + '</option>' + replyToOptionsHtml( notification.reply_to ) + '</select>' +
				'</label>' +
				'<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( cfg.i18n.subject ) + '</span>' +
					'<input type="text" data-role="subject" value="' + escapeAttr( notification.subject ) + '">' +
					'<small>' + escapeHtml( cfg.i18n.subjectHint ) + '</small>' +
				'</label>' +
				'<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( cfg.i18n.body ) + '</span>' +
					'<textarea data-role="body" rows="5">' + escapeHtml( notification.body ) + '</textarea>' +
					'<small>' + escapeHtml( cfg.i18n.bodyHint ) + '</small>' +
				'</label>' +
				'<label class="logicoo-form-notification-checkbox">' +
					'<input type="checkbox" data-role="attach_pdf"' + ( notification.attach_pdf ? ' checked' : '' ) + '> ' +
					escapeHtml( cfg.i18n.attachPdf ) +
				'</label>' +
				'<p class="logicoo-form-notification-hint">' + escapeHtml( cfg.i18n.attachPdfHint ) + '</p>' +
				'<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( cfg.i18n.attachFiles ) + '</span>' +
					'<select data-role="attach_files">' +
						[ [ 'auto', 'attachFilesAuto' ], [ 'yes', 'attachFilesYes' ], [ 'no', 'attachFilesNo' ] ].map( function ( mode ) {
							return '<option value="' + mode[ 0 ] + '"' + ( mode[ 0 ] === notification.attach_files ? ' selected' : '' ) + '>' + escapeHtml( cfg.i18n[ mode[ 1 ] ] ) + '</option>';
						} ).join( '' ) +
					'</select>' +
					'<small>' + escapeHtml( cfg.i18n.attachFilesHint ) + '</small>' +
				'</label>' +
				renderConditionsEditor( notification ) +
			'</div>'
		);
	}

	// P-18 — ridisegno che conserva fuoco, clic e testo digitato (`preserve-focus.js`), impostato in `init()`.
	var focusKeeper = null;

	function render() {
		if ( focusKeeper ) {
			focusKeeper.render();
			return;
		}

		renderList();
	}

	function renderList() {
		var listEl = document.getElementById( 'logicoo-form-notifications-list' );

		if ( ! listEl ) {
			return;
		}

		listEl.innerHTML = State.data.length
			? State.data.map( renderNotification ).join( '' )
			: '';
	}

	function findNotificationId( target ) {
		var card = target.closest( '[data-notification-id]' );
		return card ? card.getAttribute( 'data-notification-id' ) : null;
	}

	function handleClick( event ) {
		var role = event.target.getAttribute( 'data-role' );
		var notificationId = findNotificationId( event.target );

		if ( 'notification-remove' === role && notificationId ) {
			if ( window.confirm( cfg.i18n.deleteConfirm ) ) { // eslint-disable-line no-alert
				State.remove( notificationId );
			}

			return;
		}

		if ( ! notificationId ) {
			return;
		}

		var notification = State.get( notificationId );

		if ( ! notification ) {
			return;
		}

		if ( 'condition-add' === role ) {
			var next = notification.conditions.slice();
			next.push( { target: ( cfg.fields || [] )[ 0 ] ? cfg.fields[ 0 ].id : '', type: 'any', val: '' } );
			State.update( notificationId, 'conditions', next );
			return;
		}

		if ( 'condition-remove' === role ) {
			var row = event.target.closest( '[data-condition-index]' );
			var idx = parseInt( row.getAttribute( 'data-condition-index' ), 10 );
			var withoutRemoved = notification.conditions.slice();
			withoutRemoved.splice( idx, 1 );
			State.update( notificationId, 'conditions', withoutRemoved );
		}
	}

	function handleChange( event ) {
		var role = event.target.getAttribute( 'data-role' );
		var notificationId = findNotificationId( event.target );

		if ( ! notificationId ) {
			return;
		}

		var notification = State.get( notificationId );

		if ( ! notification ) {
			return;
		}

		if ( 'to' === role || 'cc' === role || 'bcc' === role || 'reply_to' === role || 'subject' === role || 'body' === role || 'attach_files' === role ) {
			State.update( notificationId, role, event.target.value );
			return;
		}

		if ( 'attach_pdf' === role ) {
			State.update( notificationId, 'attach_pdf', event.target.checked );
			return;
		}

		if ( 'cond-logic' === role ) {
			State.update( notificationId, 'cond_logic', event.target.value );
			return;
		}

		var row = event.target.closest( '[data-condition-index]' );

		if ( ! row ) {
			return;
		}

		var idx = parseInt( row.getAttribute( 'data-condition-index' ), 10 );
		var updated = notification.conditions.map( function ( condition ) {
			return Object.assign( {}, condition );
		} );

		if ( 'condition-target' === role ) {
			updated[ idx ].target = event.target.value;
		} else if ( 'condition-type' === role ) {
			updated[ idx ].type = event.target.value;
		} else if ( 'condition-value' === role ) {
			updated[ idx ].val = event.target.value;
		}

		State.update( notificationId, 'conditions', updated );
	}

	function init() {
		var container = document.getElementById( 'logicoo-form-notifications' );

		if ( ! container ) {
			return;
		}

		State.init();

		if ( window.LogicooFormPreserveFocus ) {
			focusKeeper = window.LogicooFormPreserveFocus.create( container, renderList );
		}

		render();

		container.addEventListener( 'click', handleClick );
		container.addEventListener( 'change', handleChange );

		var addBtn = document.getElementById( 'logicoo-form-notifications-add' );

		if ( addBtn ) {
			addBtn.addEventListener( 'click', function () {
				State.add();
			} );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	LFN.State = State;
	LFN.replyToOptionsHtml = replyToOptionsHtml;
} )( window.LogicooFormNotifications, window.LogicooFormNotificationsData || { fields: [], i18n: {} } );
