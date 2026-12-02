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
 * ri-renderizza le zone di ogni notifica leggendo lo stato aggiornato. Il corpo fa eccezione (NB-001): l'editor sta
 * in una zona mai ridisegnata e il suo valore entra nello stato con `State.set()`, senza ridisegno.
 */
window.LogicooFormNotifications = window.LogicooFormNotifications || {};

( function ( LFN, cfg ) {
	'use strict';

	// QC-026 — editor delle condizioni comune (`conditions-editor.js`, dipendenza dichiarata di questo script).
	var ConditionsEditor = window.LogicooFormConditionsEditor;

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
			blocks: [],
			attach_pdf: false,
			attach_files: 'auto',
			send_on: 'saved',
			language: 'auto',
			// BK-040 — evento di calendario `.ics` (spento di default).
			ics_enabled: false,
			ics_link: false,
			ics_date_field: '',
			ics_time_field: '',
			ics_end_field: '',
			ics_duration: 60,
			ics_title: '',
			ics_location: '',
			ics_description: ''
		};
	}

	var ICS_TEXT_KEYS = [ 'ics_date_field', 'ics_time_field', 'ics_end_field', 'ics_title', 'ics_location', 'ics_description' ];

	/**
	 * Durata in minuti fra 1 e 10080 (una settimana), 60 se non valida, come `NotificationRepository`.
	 */
	function icsDuration( value ) {
		var minutes = parseInt( value, 10 );

		return minutes >= 1 && minutes <= 10080 ? minutes : 60;
	}

	function blockKey() {
		return 'b' + Math.floor( Math.random() * 1e9 ).toString( 36 );
	}

	// NB-005 — blocco con una chiave interna `_key` (stabile anche se il nome cambia; il server non la salva).
	function normalizeBlock( block ) {
		return {
			_key: 'string' === typeof block._key && block._key ? block._key : blockKey(),
			_else: true === block._else,
			name: 'string' === typeof block.name ? block.name : '',
			cond_logic: 'or' === block.cond_logic ? 'or' : 'and',
			conditions: Array.isArray( block.conditions ) ? block.conditions : [],
			body: 'string' === typeof block.body ? block.body : '',
			else: 'string' === typeof block.else ? block.else : ''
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
				// NB-005 — blocchi condizionali, ripuliti dal server al salvataggio.
				notification.blocks = Array.isArray( item.blocks ) ? item.blocks.filter( function ( block ) {
					return block && 'object' === typeof block;
				} ).map( normalizeBlock ) : [];
				notification.attach_pdf = true === item.attach_pdf;
				notification.attach_files = -1 !== [ 'auto', 'yes', 'no' ].indexOf( item.attach_files ) ? item.attach_files : 'auto';
				notification.send_on = -1 !== [ 'saved', 'confirmed', 'cancelled' ].indexOf( item.send_on ) ? item.send_on : 'saved';
				notification.language = -1 !== [ 'auto', 'site', 'visitor' ].indexOf( item.language ) ? item.language : 'auto';
				notification.ics_enabled = true === item.ics_enabled;
				notification.ics_link = true === item.ics_link;
				notification.ics_duration = icsDuration( item.ics_duration );
				ICS_TEXT_KEYS.forEach( function ( key ) {
					notification[ key ] = 'string' === typeof item[ key ] ? item[ key ] : '';
				} );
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
		},

		// NB-001 — valore dall'editor del corpo: JSON aggiornato, nessun ridisegno.
		set: function ( id, key, value ) {
			var notification = this.get( id );

			if ( ! notification || notification[ key ] === value ) {
				return;
			}

			notification[ key ] = value;
			this.sync();
			document.dispatchEvent( new CustomEvent( 'logicoo-form:notifications-changed' ) );
		},

		block: function ( id, key ) {
			var notification = this.get( id );

			return notification ? ( notification.blocks || [] ).filter( function ( block ) {
				return block._key === key;
			} )[ 0 ] || null : null;
		},

		// NB-005 — testo di un blocco dal suo editor: come `set()`, senza ridisegno.
		setBlock: function ( id, key, prop, value ) {
			var block = this.block( id, key );

			if ( ! block || block[ prop ] === value ) {
				return;
			}

			block[ prop ] = value;
			this.sync();
			document.dispatchEvent( new CustomEvent( 'logicoo-form:notifications-changed' ) );
		},

		updateBlock: function ( id, key, props ) {
			var block = this.block( id, key );

			if ( ! block ) {
				return;
			}

			Object.keys( props ).forEach( function ( prop ) {
				block[ prop ] = props[ prop ];
			} );
			this.notify();
		},

		addBlock: function ( id ) {
			var notification = this.get( id );
			var number = 1;

			if ( ! notification ) {
				return null;
			}

			var names = notification.blocks.map( function ( block ) {
				return block.name;
			} );

			while ( -1 !== names.indexOf( 'block' + number ) ) {
				number++;
			}

			var block = normalizeBlock( { name: 'block' + number } );

			notification.blocks.push( block );
			this.notify();

			return block;
		},

		removeBlock: function ( id, key ) {
			var notification = this.get( id );

			if ( ! notification ) {
				return;
			}

			notification.blocks = notification.blocks.filter( function ( block ) {
				return block._key !== key;
			} );
			this.notify();
		}
	};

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

	function conditionsOptions( notification ) {
		return {
			name: 'lf-notif-logic-' + notification.id,
			targets: cfg.fields || [],
			i18n: cfg.i18n
		};
	}

	function conditionsValue( notification ) {
		return { logic: notification.cond_logic, conditions: notification.conditions };
	}

	function renderConditionsEditor( notification ) {
		return ConditionsEditor.html( conditionsValue( notification ), conditionsOptions( notification ) );
	}

	/**
	 * Voci di un menu di campi di un tipo (campi di primo livello del form salvato), con una prima voce vuota.
	 */
	function fieldOptionsHtml( type, selectedId, emptyLabel ) {
		return '<option value="">' + escapeHtml( emptyLabel ) + '</option>' +
			( cfg.fields || [] ).filter( function ( field ) {
				return type === field.type;
			} ).map( function ( field ) {
				return '<option value="' + escapeAttr( field.id ) + '"' + ( field.id === selectedId ? ' selected' : '' ) + '>' + escapeHtml( field.label || field.id ) + '</option>';
			} ).join( '' );
	}

	/**
	 * BK-040 — casella "Attach a calendar event (.ics)" e, se spuntata, il gruppo delle impostazioni dell'evento.
	 */
	function renderIcs( notification ) {
		var i18n = cfg.i18n;
		var hasDate = ( cfg.fields || [] ).some( function ( field ) {
			return 'datemanual' === field.type;
		} );
		var html = '<label class="logicoo-form-notification-checkbox">' +
				'<input type="checkbox" data-role="ics_enabled"' + ( notification.ics_enabled ? ' checked' : '' ) + '> ' +
				escapeHtml( i18n.icsEnabled ) +
			'</label>' +
			'<p class="logicoo-form-notification-hint">' + escapeHtml( i18n.icsEnabledHint ) + '</p>';

		if ( ! notification.ics_enabled ) {
			return html;
		}

		html += '<fieldset class="logicoo-form-notification-ics">' +
			'<legend>' + escapeHtml( i18n.icsLegend ) + '</legend>';

		if ( ! hasDate ) {
			html += '<p class="logicoo-form-notification-warning">' + escapeHtml( i18n.icsNoDateField ) + '</p>';
		}

		html += '<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( i18n.icsDateField ) + '</span>' +
				'<select data-role="ics_date_field">' + fieldOptionsHtml( 'datemanual', notification.ics_date_field, i18n.icsChooseDate ) + '</select>' +
				'<small>' + escapeHtml( i18n.icsDateFieldHint ) + '</small>' +
			'</label>' +
			'<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( i18n.icsTimeField ) + '</span>' +
				'<select data-role="ics_time_field">' + fieldOptionsHtml( 'time', notification.ics_time_field, i18n.icsAllDay ) + '</select>' +
			'</label>';

		if ( notification.ics_time_field ) {
			html += '<label class="logicoo-form-notification-field">' +
					'<span>' + escapeHtml( i18n.icsEndField ) + '</span>' +
					'<select data-role="ics_end_field">' + fieldOptionsHtml( 'time', notification.ics_end_field, i18n.icsUseDuration ) + '</select>' +
				'</label>';

			if ( ! notification.ics_end_field ) {
				html += '<label class="logicoo-form-notification-field">' +
						'<span>' + escapeHtml( i18n.icsDuration ) + '</span>' +
						'<input type="number" min="1" max="10080" step="1" data-role="ics_duration" value="' + escapeAttr( String( notification.ics_duration ) ) + '">' +
					'</label>';
			}
		}

		html += '<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( i18n.icsTitle ) + '</span>' +
				'<input type="text" data-role="ics_title" value="' + escapeAttr( notification.ics_title ) + '">' +
				'<small>' + escapeHtml( i18n.icsTitleHint ) + '</small>' +
			'</label>' +
			'<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( i18n.icsLocation ) + '</span>' +
				'<input type="text" data-role="ics_location" value="' + escapeAttr( notification.ics_location ) + '">' +
			'</label>' +
			'<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( i18n.icsDescription ) + '</span>' +
				'<textarea data-role="ics_description" rows="3">' + escapeHtml( notification.ics_description ) + '</textarea>' +
				'<small>' + escapeHtml( i18n.icsTextsHint ) + '</small>' +
			'</label>';

		if ( 'cancelled' === notification.send_on ) {
			html += '<p class="logicoo-form-notification-hint">' + escapeHtml( i18n.icsCancelHint ) + '</p>';
		} else {
			// BK-043 — link "Add to calendar" nella pagina di conferma (non per la notifica di annullamento).
			html += '<label class="logicoo-form-notification-checkbox">' +
					'<input type="checkbox" data-role="ics_link"' + ( notification.ics_link ? ' checked' : '' ) + '> ' +
					escapeHtml( i18n.icsLink ) +
				'</label>' +
				'<p class="logicoo-form-notification-hint">' + escapeHtml( i18n.icsLinkHint ) + '</p>';
		}

		return html + '</fieldset>';
	}

	/**
	 * ML-006 (M4) — lingua dell'email, solo con un plugin multilingue attivo (senza, il valore salvato resta).
	 *
	 * @param {Object} notification Notifica.
	 * @return {string}
	 */
	function renderLanguage( notification ) {
		if ( ! cfg.multilingual ) {
			return '';
		}

		return '<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( cfg.i18n.language ) + '</span>' +
				'<select data-role="language">' +
					[ [ 'auto', 'languageAuto' ], [ 'site', 'languageSite' ], [ 'visitor', 'languageVisitor' ] ].map( function ( item ) {
						return '<option value="' + item[ 0 ] + '"' + ( item[ 0 ] === notification.language ? ' selected' : '' ) + '>' + escapeHtml( cfg.i18n[ item[ 1 ] ] ) + '</option>';
					} ).join( '' ) +
				'</select>' +
				'<small>' + escapeHtml( cfg.i18n.languageHint ) + '</small>' +
			'</label>';
	}

	// NB-001 — zone ridisegnate del guscio di una notifica: prima del corpo e dopo il corpo.
	function renderTop( notification, index ) {
		return (
			'<div class="logicoo-form-notification-header">' +
				'<h3>' + escapeHtml( cfg.i18n.notificationTitle ) + ' ' + ( index + 1 ) + '</h3>' +
				'<button type="button" class="button-link-delete" data-role="notification-remove" aria-label="' + escapeAttr( cfg.i18n.deleteNotification ) + '">' + escapeHtml( cfg.i18n.deleteNotification ) + '</button>' +
			'</div>' +
			// BK-034 — momento d'invio, prima dei destinatari.
			'<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( cfg.i18n.sendOn ) + '</span>' +
				'<select data-role="send_on">' +
					[ [ 'saved', 'sendOnSaved' ], [ 'confirmed', 'sendOnConfirmed' ], [ 'cancelled', 'sendOnCancelled' ] ].map( function ( item ) {
						return '<option value="' + item[ 0 ] + '"' + ( item[ 0 ] === notification.send_on ? ' selected' : '' ) + '>' + escapeHtml( cfg.i18n[ item[ 1 ] ] ) + '</option>';
					} ).join( '' ) +
				'</select>' +
				'<small>' + escapeHtml( cfg.i18n.sendOnHint ) + '</small>' +
			'</label>' +
			renderLanguage( notification ) +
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
			'</label>'
		);
	}

	function renderBottom( notification ) {
		return (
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
			renderIcs( notification ) +
			renderConditionsEditor( notification )
		);
	}

	// P-18 — ridisegno che conserva fuoco, clic e testo digitato (`preserve-focus.js`), impostato in `init()`.
	var focusKeeper = null;

	// NB-010 — vero durante un'azione che sposta il fuoco da sé (blocco aggiunto o tolto, testo "altrimenti"): niente
	// ripristino automatico, che leggerebbe prima un altro controllo.
	var ownFocus = false;

	function withOwnFocus( action, target ) {
		ownFocus = true;

		try {
			action();
		} finally {
			ownFocus = false;
		}

		setTimeout( target, 0 );
	}

	function render() {
		if ( focusKeeper && ! ownFocus ) {
			focusKeeper.render();
			return;
		}

		renderList();
	}

	var editorCfg = cfg.editor || { rich: false, canUpload: false, placeholders: [] };

	function safeId( value ) {
		return String( value ).replace( /[^a-zA-Z0-9_-]/g, '' );
	}

	// NB-001 — id del `<textarea>` del corpo (id della notifica già ripulito da `sanitize_key()`, ripulito di nuovo).
	function bodyId( notificationId ) {
		return 'logicoo-form-nbody-' + safeId( notificationId );
	}

	// NB-005 — id del `<textarea>` del testo di un blocco (`else`: testo "altrimenti").
	function blockEditorId( notificationId, key, part ) {
		return 'logicoo-form-nblock-' + safeId( notificationId ) + '-' + safeId( key ) + ( 'else' === part ? '-else' : '' );
	}

	function blockConditionsOptions( notificationId, block ) {
		return {
			name: 'lf-nblock-logic-' + safeId( notificationId ) + '-' + safeId( block._key ),
			targets: cfg.fields || [],
			i18n: Object.assign( {}, cfg.i18n, { conditionsTitle: cfg.i18n.blockConditionsTitle, noConditions: cfg.i18n.blockNoConditions } )
		};
	}

	function blockConditionsValue( block ) {
		return { logic: block.cond_logic, conditions: block.conditions };
	}

	function menuItemsHtml( items ) {
		return items.map( function ( item ) {
			return '<li role="none"><button type="button" role="menuitem" tabindex="-1" data-role="insert-item" data-tag="' + escapeAttr( item.tag ) + '">' +
				'<span>' + escapeHtml( item.label ) + '</span> <code>' + escapeHtml( item.tag ) + '</code></button></li>';
		} ).join( '' );
	}

	function blockMenuItems( notification ) {
		return ( notification.blocks || [] ).filter( function ( block ) {
			return '' !== block.name;
		} ).map( function ( block ) {
			return { tag: '{if:' + block.name + '}', label: block.name };
		} );
	}

	function insertMenuHtml( editorId, menuId, label, items, hidden ) {
		return (
			'<div class="logicoo-form-notification-insert" data-editor="' + escapeAttr( editorId ) + '"' + ( hidden ? ' hidden' : '' ) + '>' +
				'<button type="button" class="button" data-role="insert-open" aria-haspopup="true" aria-expanded="false" aria-controls="' + escapeAttr( menuId ) + '">' + escapeHtml( label ) + '</button>' +
				'<ul class="logicoo-form-notification-insert-menu" role="menu" id="' + escapeAttr( menuId ) + '" aria-label="' + escapeAttr( label ) + '" hidden>' +
					menuItemsHtml( items ) +
				'</ul>' +
			'</div>'
		);
	}

	// Un editor (corpo, testo di un blocco o testo "altrimenti"): etichetta, menu, `<textarea>`, avvisi.
	function editorFieldHtml( id, label, role, value, rows, extraMenu, hints ) {
		var describedBy = hints.map( function ( hint, index ) {
			return id + '-hint' + index;
		} ).concat( [ id + '-warning' ] ).join( ' ' );

		return (
			'<span id="' + escapeAttr( id ) + '-label" class="logicoo-form-notification-editor-label">' + escapeHtml( label ) + '</span>' +
			'<div class="logicoo-form-notification-insert-bar">' +
				insertMenuHtml( id, id + '-fields', cfg.i18n.insertField || 'Insert field', editorCfg.placeholders || [], false ) +
				( extraMenu || '' ) +
			'</div>' +
			'<textarea id="' + escapeAttr( id ) + '" data-role="' + escapeAttr( role ) + '" rows="' + rows + '" aria-labelledby="' + escapeAttr( id ) + '-label" aria-describedby="' + escapeAttr( describedBy ) + '">' + escapeHtml( value ) + '</textarea>' +
			hints.map( function ( hint, index ) {
				return '<small id="' + escapeAttr( id + '-hint' + index ) + '">' + escapeHtml( hint ) + '</small>';
			} ).join( '' ) +
			'<p class="logicoo-form-notification-warning" id="' + escapeAttr( id ) + '-warning" data-role="editor-warning" aria-live="polite"></p>'
		);
	}

	// Zona del corpo: creata una volta per notifica e mai ridisegnata (TinyMCE non sopravvive a `innerHTML`).
	function renderBodyZone( notification ) {
		var id = bodyId( notification.id );
		var blockMenu = insertMenuHtml( id, id + '-blocks', cfg.i18n.insertBlock || 'Insert block', blockMenuItems( notification ), 0 === blockMenuItems( notification ).length );

		return (
			'<div class="logicoo-form-notification-field logicoo-form-notification-body">' +
				editorFieldHtml( id, cfg.i18n.body, 'body', notification.body, 8, blockMenu, [ cfg.i18n.bodyHint, cfg.i18n.bodyHtmlHint || '' ] ) +
			'</div>' +
			'<div class="logicoo-form-notification-blocks">' +
				'<h4 id="' + escapeAttr( id ) + '-blocks-title">' + escapeHtml( cfg.i18n.blocksTitle || '' ) + '</h4>' +
				'<p class="logicoo-form-notification-hint">' + escapeHtml( cfg.i18n.blocksHint || '' ) + '</p>' +
				'<div data-role="block-list"></div>' +
				'<button type="button" class="button" data-role="block-add">' + escapeHtml( cfg.i18n.addBlock || '' ) + '</button>' +
			'</div>'
		);
	}

	function createShell( notification ) {
		var shell = document.createElement( 'div' );

		shell.className = 'logicoo-form-notification-card';
		shell.setAttribute( 'data-notification-id', notification.id );
		shell.innerHTML = '<div data-zone="top"></div><div data-zone="body">' + renderBodyZone( notification ) + '</div><div data-zone="bottom"></div>';

		return shell;
	}

	function hasElse( block ) {
		return true === block._else || '' !== block.else;
	}

	function blockNameProblem( notification, block ) {
		if ( '' === block.name ) {
			return cfg.i18n.blockNameEmpty;
		}

		var first = ( notification.blocks || [] ).filter( function ( other ) {
			return other.name === block.name;
		} )[ 0 ];

		return first && first._key !== block._key ? cfg.i18n.blockNameDuplicate : '';
	}

	// Zona ridisegnata di un blocco: titolo, nome, condizioni, eliminazione.
	function renderBlockMeta( notification, block, index ) {
		var id = blockEditorId( notification.id, block._key );
		var problem = blockNameProblem( notification, block );

		return (
			'<div class="logicoo-form-notification-block-header">' +
				'<h5 id="' + escapeAttr( id ) + '-title">' + escapeHtml( String( cfg.i18n.blockTitle || '%d' ).replace( '%d', index + 1 ) ) + '</h5>' +
				'<button type="button" class="button-link-delete" data-role="block-remove">' + escapeHtml( cfg.i18n.deleteBlock || '' ) + '</button>' +
			'</div>' +
			'<label class="logicoo-form-notification-field">' +
				'<span>' + escapeHtml( cfg.i18n.blockName || '' ) + '</span>' +
				'<input type="text" data-role="block-name" maxlength="40" value="' + escapeAttr( block.name ) + '" aria-describedby="' + escapeAttr( id ) + '-name-hint ' + escapeAttr( id ) + '-name-problem"' + ( problem ? ' aria-invalid="true"' : '' ) + '>' +
				'<small id="' + escapeAttr( id ) + '-name-hint">' + escapeHtml( cfg.i18n.blockNameHint || '' ) + ( '' !== block.name ? ' <code>{if:' + escapeHtml( block.name ) + '}</code>' : '' ) + '</small>' +
				'<small class="logicoo-form-notification-problem" id="' + escapeAttr( id ) + '-name-problem">' + escapeHtml( problem ) + '</small>' +
			'</label>' +
			ConditionsEditor.html( blockConditionsValue( block ), blockConditionsOptions( notification.id, block ) )
		);
	}

	function renderElseToggle( block ) {
		return hasElse( block )
			? '<button type="button" class="button-link" data-role="block-else-remove">' + escapeHtml( cfg.i18n.blockElseRemove || '' ) + '</button>'
			: '<button type="button" class="button" data-role="block-else-add">' + escapeHtml( cfg.i18n.blockElseAdd || '' ) + '</button>';
	}

	function createBlockShell( notification, block ) {
		var shell = document.createElement( 'div' );
		var id = blockEditorId( notification.id, block._key );

		shell.className = 'logicoo-form-notification-block';
		shell.setAttribute( 'data-block-key', block._key );
		shell.setAttribute( 'role', 'group' );
		shell.setAttribute( 'aria-labelledby', id + '-title' );
		shell.innerHTML =
			'<div data-zone="block-meta"></div>' +
			'<div data-zone="block-body" class="logicoo-form-notification-field">' + editorFieldHtml( id, cfg.i18n.blockText || '', 'block-text', block.body, 4, '', [] ) + '</div>' +
			'<div data-zone="block-else-toggle"></div>' +
			'<div data-zone="block-else" class="logicoo-form-notification-field"></div>';

		return shell;
	}

	/**
	 * Blocchi di una notifica (NB-005, docs/ARCHITECTURE.md §61.5): stessa riconciliazione delle notifiche, per chiave
	 * interna `_key` (il nome cambia); si ridisegnano titolo, nome, condizioni e il pulsante "altrimenti", mai gli editor.
	 */
	function renderBlocks( shell, notification ) {
		var list = shell.querySelector( '[data-role="block-list"]' );

		if ( ! list ) {
			return;
		}

		var existing = {};

		Array.prototype.forEach.call( list.querySelectorAll( ':scope > [data-block-key]' ), function ( blockShell ) {
			existing[ blockShell.getAttribute( 'data-block-key' ) ] = blockShell;
		} );

		( notification.blocks || [] ).forEach( function ( block, index ) {
			var blockShell = existing[ block._key ];
			var created = ! blockShell;
			var elseId = blockEditorId( notification.id, block._key, 'else' );
			var elseZone;

			if ( created ) {
				blockShell = createBlockShell( notification, block );
				list.appendChild( blockShell );
			}

			delete existing[ block._key ];
			blockShell.querySelector( '[data-zone="block-meta"]' ).innerHTML = renderBlockMeta( notification, block, index );
			blockShell.querySelector( '[data-zone="block-else-toggle"]' ).innerHTML = renderElseToggle( block );

			if ( created ) {
				Editors.init( blockEditorId( notification.id, block._key ), cfg.i18n.blockText, function ( value ) {
					State.setBlock( notification.id, block._key, 'body', value );
				} );
			}

			elseZone = blockShell.querySelector( '[data-zone="block-else"]' );

			if ( hasElse( block ) && ! document.getElementById( elseId ) ) {
				elseZone.innerHTML = editorFieldHtml( elseId, cfg.i18n.blockElse || '', 'block-text', block.else, 4, '', [] );
				Editors.init( elseId, cfg.i18n.blockElse, function ( value ) {
					State.setBlock( notification.id, block._key, 'else', value );
				} );
			} else if ( ! hasElse( block ) && document.getElementById( elseId ) ) {
				Editors.remove( elseId );
				elseZone.innerHTML = '';
			}
		} );

		Object.keys( existing ).forEach( function ( key ) {
			Editors.remove( blockEditorId( notification.id, key ) );
			Editors.remove( blockEditorId( notification.id, key, 'else' ) );
			existing[ key ].parentNode.removeChild( existing[ key ] );
		} );

		// Menu "Insert block": voci aggiornate solo a menu chiuso, nascosto senza blocchi con un nome.
		var menu = document.getElementById( bodyId( notification.id ) + '-blocks' );
		var items = blockMenuItems( notification );

		if ( menu && menu.hidden ) {
			menu.innerHTML = menuItemsHtml( items );
			menu.parentNode.hidden = 0 === items.length;
		}

		Editors.warn( bodyId( notification.id ), notification.body );
	}

	/**
	 * Riconciliazione per id (docs/ARCHITECTURE.md §61.5): un guscio per notifica, creato una volta; si ridisegnano
	 * solo le zone prima e dopo il corpo e le parti dei blocchi senza editor. Le notifiche non si riordinano: una nuova
	 * va in fondo, una tolta perde prima i suoi editor.
	 */
	function renderList() {
		var listEl = document.getElementById( 'logicoo-form-notifications-list' );

		if ( ! listEl ) {
			return;
		}

		var existing = {};

		Array.prototype.forEach.call( listEl.querySelectorAll( ':scope > [data-notification-id]' ), function ( shell ) {
			existing[ shell.getAttribute( 'data-notification-id' ) ] = shell;
		} );

		State.data.forEach( function ( notification, index ) {
			var shell = existing[ notification.id ];
			var created = ! shell;

			if ( created ) {
				shell = createShell( notification );
				listEl.appendChild( shell );
			}

			delete existing[ notification.id ];
			shell.querySelector( '[data-zone="top"]' ).innerHTML = renderTop( notification, index );
			shell.querySelector( '[data-zone="bottom"]' ).innerHTML = renderBottom( notification );

			if ( created ) {
				Editors.init( bodyId( notification.id ), cfg.i18n.body, function ( value ) {
					State.set( notification.id, 'body', value );
				}, function () {
					return LFN.unknownBlocks( State.get( notification.id ) );
				} );
			}

			renderBlocks( shell, notification );
		} );

		Object.keys( existing ).forEach( function ( id ) {
			Array.prototype.forEach.call( existing[ id ].querySelectorAll( 'textarea[id]' ), function ( textarea ) {
				Editors.remove( textarea.id );
			} );
			existing[ id ].parentNode.removeChild( existing[ id ] );
		} );
	}

	/**
	 * NB-001…NB-003, NB-005, NB-010 — editor classico di WordPress (`wp.editor`, `editor.js`) su un `<textarea>`: corpo,
	 * testo di un blocco, testo "altrimenti". Se manca o non parte resta il `<textarea>` (NB-008). Il valore torna nello
	 * stato senza ridisegno, e solo dopo una modifica: un testo non toccato non viene mai riscritto.
	 */
	var Editors = {
		timers: {},
		entries: {},

		available: function () {
			return !! ( window.wp && window.wp.editor && 'function' === typeof window.wp.editor.initialize );
		},

		settings: function ( id, label ) {
			var self = this;

			return {
				tinymce: editorCfg.rich ? {
					wpautop: true,
					plugins: 'hr,lists,paste,tabfocus,wordpress,wpautoresize,wpdialogs,wpeditimage,wplink,wpview',
					toolbar1: 'formatselect,bold,italic,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,hr,undo,redo',
					toolbar2: '',
					block_formats: 'Paragraph=p;Heading 2=h2;Heading 3=h3',
					wpeditimage_disable_captions: true,
					setup: function ( editor ) {
						// Tasti e clic nell'iframe non arrivano al documento: l'avviso delle modifiche non salvate
						// (`unsaved-changes.js`) fotografa il form al primo gesto, prima che il testo cambi.
						editor.on( 'keydown mousedown', function () {
							document.dispatchEvent( new CustomEvent( 'keydown' ) );
						} );
						editor.on( 'input change undo redo ExecCommand keyup', function ( event ) {
							// Tasti che non cambiano il testo (frecce, Tab) non contano.
							if ( 'keyup' === event.type && ! editor.isDirty() ) {
								return;
							}

							self.schedule( id );
						} );
						editor.on( 'init', function () {
							editor.getBody().setAttribute( 'aria-label', label );
							var frame = editor.iframeElement || ( editor.getContainer() && editor.getContainer().querySelector( 'iframe' ) );

							if ( frame ) {
								frame.setAttribute( 'title', label );
							}
						} );
					}
				} : false,
				quicktags: { buttons: 'strong,em,link,ul,ol,li,block,close' },
				mediaButtons: !! editorCfg.canUpload
			};
		},

		/**
		 * @param {string}   id       Id del `<textarea>`.
		 * @param {string}   label    Nome accessibile dell'area di scrittura.
		 * @param {Function} onValue  Riceve il valore dopo una modifica.
		 * @param {Function} [extras] Avvisi in più (testi) per questo editor.
		 */
		init: function ( id, label, onValue, extras ) {
			var textarea = document.getElementById( id );

			if ( ! textarea ) {
				return;
			}

			this.entries[ id ] = { onValue: onValue, extras: extras || null };

			textarea.addEventListener( 'input', function () {
				Editors.schedule( id );
			} );

			if ( this.available() ) {
				try {
					window.wp.editor.initialize( id, this.settings( id, label ) );
				} catch ( error ) {
					// Resta il `<textarea>`.
				}
			}

			this.warn( id, textarea.value );
		},

		remove: function ( id ) {
			clearTimeout( this.timers[ id ] );
			delete this.timers[ id ];
			delete this.entries[ id ];

			if ( this.available() && 'function' === typeof window.wp.editor.remove ) {
				try {
					window.wp.editor.remove( id );
				} catch ( error ) {
					// Editor mai partito.
				}
			}
		},

		visual: function ( id ) {
			var tiny = window.tinymce && window.tinymce.get ? window.tinymce.get( id ) : null;

			return tiny && ! tiny.isHidden() ? tiny : null;
		},

		value: function ( id ) {
			if ( this.available() && 'function' === typeof window.wp.editor.getContent ) {
				return window.wp.editor.getContent( id );
			}

			var textarea = document.getElementById( id );

			return textarea ? textarea.value : '';
		},

		schedule: function ( id ) {
			var self = this;

			clearTimeout( this.timers[ id ] );
			this.timers[ id ] = setTimeout( function () {
				self.sync( id );
			}, 300 );
		},

		sync: function ( id ) {
			clearTimeout( this.timers[ id ] );
			delete this.timers[ id ];

			var entry = this.entries[ id ];
			var value = this.value( id );

			if ( entry && entry.onValue ) {
				entry.onValue( value );
			}

			this.warn( id, value );
		},

		syncAll: function () {
			var self = this;

			Object.keys( this.timers ).forEach( function ( id ) {
				self.sync( id );
			} );
		},

		// NB-010, NB-002, NB-005 — avvisi: immagini senza testo alternativo, gallerie e video, blocchi sconosciuti.
		warn: function ( id, html ) {
			var target = document.getElementById( id + '-warning' );
			var entry = this.entries[ id ];

			if ( ! target ) {
				return;
			}

			if ( undefined === html ) {
				var textarea = document.getElementById( id );

				html = textarea ? textarea.value : '';

				if ( this.visual( id ) ) {
					html = this.value( id );
				}
			}

			var count = LFN.imagesWithoutAlt( html );
			var texts = [];

			if ( count > 0 ) {
				texts.push( 1 === count ? cfg.i18n.imageNoAltOne : String( cfg.i18n.imageNoAltMany ).replace( '%d', count ) );
			}

			if ( LFN.hasMediaShortcodes( html ) ) {
				texts.push( cfg.i18n.mediaNotInEmail );
			}

			if ( entry && entry.extras ) {
				texts = texts.concat( entry.extras( html ) );
			}

			var text = texts.join( ' ' );

			if ( target.textContent !== text ) {
				target.textContent = text;
			}
		},

		// NB-003, NB-005 — inserimento nel punto del cursore, nella scheda Visivo o Codice.
		insert: function ( id, tag ) {
			var tiny = this.visual( id );

			if ( tiny ) {
				tiny.focus();
				tiny.insertContent( escapeHtml( tag ) );
			} else {
				var textarea = document.getElementById( id );

				if ( ! textarea ) {
					return;
				}

				textarea.focus();
				var start = 'number' === typeof textarea.selectionStart ? textarea.selectionStart : textarea.value.length;
				var end = 'number' === typeof textarea.selectionEnd ? textarea.selectionEnd : start;

				textarea.value = textarea.value.slice( 0, start ) + tag + textarea.value.slice( end );
				textarea.selectionStart = textarea.selectionEnd = start + tag.length;
			}

			this.sync( id );

			if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
				window.wp.a11y.speak( String( cfg.i18n.inserted || '%s' ).replace( '%s', tag ) );
			}
		},

		// NB-005 — rinomina di un blocco: `{if:vecchio}` diventa `{if:nuovo}` nel testo dell'editor.
		replace: function ( id, from, to ) {
			var tiny = this.visual( id );

			if ( tiny ) {
				var content = tiny.getContent();

				if ( -1 === content.indexOf( from ) ) {
					return;
				}

				tiny.setContent( content.split( from ).join( to ) );
			} else {
				var textarea = document.getElementById( id );

				if ( ! textarea || -1 === textarea.value.indexOf( from ) ) {
					return;
				}

				textarea.value = textarea.value.split( from ).join( to );
			}

			this.sync( id );
		}
	};

	/**
	 * Nome di un blocco come lo salva il server (`sanitize_key()`, 40 caratteri): minuscole, cifre, `-` e `_`; gli spazi
	 * diventano `-`.
	 *
	 * @param {string} value Nome scritto.
	 * @return {string}
	 */
	LFN.blockName = function ( value ) {
		return String( value || '' ).toLowerCase().trim().replace( /\s+/g, '-' ).replace( /[^a-z0-9_-]/g, '' ).slice( 0, 40 );
	};

	/**
	 * Avvisi per i `{if:nome}` del corpo senza un blocco con quel nome (NB-005).
	 *
	 * @param {Object} notification Notifica.
	 * @return {string[]}
	 */
	LFN.unknownBlocks = function ( notification ) {
		if ( ! notification ) {
			return [];
		}

		var names = ( notification.blocks || [] ).map( function ( block ) {
			return block.name;
		} );
		var seen = {};

		( String( notification.body || '' ).match( /\{if:[a-z0-9_-]{1,40}\}/g ) || [] ).forEach( function ( tag ) {
			if ( -1 === names.indexOf( tag.slice( 4, -1 ) ) ) {
				seen[ tag ] = true;
			}
		} );

		var unknown = Object.keys( seen );

		return unknown.length ? [ String( cfg.i18n.blockUnknown || '%s' ).replace( '%s', unknown.join( ', ' ) ) ] : [];
	};

	/**
	 * Numero di `<img>` senza testo alternativo in un corpo HTML (NB-010).
	 *
	 * @param {string} html Corpo.
	 * @return {number}
	 */
	LFN.imagesWithoutAlt = function ( html ) {
		return ( String( html || '' ).match( /<img\b[^>]*>/gi ) || [] ).filter( function ( tag ) {
			var alt = tag.match( /\salt\s*=\s*("([^"]*)"|'([^']*)')/i );

			return ! alt || '' === String( alt[ 2 ] || alt[ 3 ] || '' ).trim();
		} ).length;
	};

	/**
	 * Se il corpo contiene shortcode della Libreria che un'email non mostra (NB-002, tolti all'invio).
	 *
	 * @param {string} html Corpo.
	 * @return {boolean}
	 */
	LFN.hasMediaShortcodes = function ( html ) {
		return /\[(gallery|playlist|audio|video|embed)\b/i.test( String( html || '' ) );
	};

	/**
	 * Menu "Insert field" (modello *menu button* WAI-ARIA): frecce, Inizio/Fine, Esc e Tab chiudono, fuoco restituito.
	 */
	var InsertMenu = {
		open: function ( button ) {
			var menu = document.getElementById( button.getAttribute( 'aria-controls' ) );

			if ( ! menu ) {
				return;
			}

			this.closeAll( button );
			menu.hidden = false;
			button.setAttribute( 'aria-expanded', 'true' );

			var first = menu.querySelector( '[role="menuitem"]' );

			if ( first ) {
				first.focus();
			}
		},

		close: function ( button, focusButton ) {
			var menu = document.getElementById( button.getAttribute( 'aria-controls' ) );

			if ( menu ) {
				menu.hidden = true;
			}

			button.setAttribute( 'aria-expanded', 'false' );

			if ( focusButton ) {
				button.focus();
			}
		},

		closeAll: function ( except ) {
			var self = this;

			Array.prototype.forEach.call( document.querySelectorAll( '[data-role="insert-open"][aria-expanded="true"]' ), function ( button ) {
				if ( button !== except ) {
					self.close( button, false );
				}
			} );
		},

		keydown: function ( event ) {
			var item = event.target.closest( '[role="menuitem"]' );
			var menu = item ? item.closest( '[role="menu"]' ) : null;

			if ( ! menu ) {
				return;
			}

			var items = Array.prototype.slice.call( menu.querySelectorAll( '[role="menuitem"]' ) );
			var index = items.indexOf( item );
			var button = menu.parentNode.querySelector( '[data-role="insert-open"]' );
			var next = null;

			if ( 'ArrowDown' === event.key ) {
				next = items[ ( index + 1 ) % items.length ];
			} else if ( 'ArrowUp' === event.key ) {
				next = items[ ( index - 1 + items.length ) % items.length ];
			} else if ( 'Home' === event.key ) {
				next = items[ 0 ];
			} else if ( 'End' === event.key ) {
				next = items[ items.length - 1 ];
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				this.close( button, true );
				return;
			} else if ( 'Tab' === event.key ) {
				this.close( button, false );
				return;
			}

			if ( next ) {
				event.preventDefault();
				next.focus();
			}
		}
	};

	function findNotificationId( target ) {
		var card = target.closest( '[data-notification-id]' );
		return card ? card.getAttribute( 'data-notification-id' ) : null;
	}

	/**
	 * Clic dentro un blocco (NB-005): eliminazione, testo "altrimenti", condizioni del blocco.
	 *
	 * @return {boolean} Se l'evento riguardava un blocco.
	 */
	function handleBlockClick( event, role, notificationId ) {
		var blockShell = event.target.closest( '[data-block-key]' );
		var key = blockShell ? blockShell.getAttribute( 'data-block-key' ) : null;
		var block = key ? State.block( notificationId, key ) : null;

		if ( ! block ) {
			return false;
		}

		var shellSelector = '[data-notification-id="' + safeId( notificationId ) + '"]';

		if ( 'block-remove' === role ) {
			if ( window.confirm( cfg.i18n.deleteBlockConfirm ) ) { // eslint-disable-line no-alert
				withOwnFocus( function () {
					State.removeBlock( notificationId, key );
				}, function () {
					var add = document.querySelector( shellSelector + ' [data-role="block-add"]' );

					if ( add ) {
						add.focus();
					}
				} );
			}

			return true;
		}

		if ( 'block-else-add' === role || 'block-else-remove' === role ) {
			var adding = 'block-else-add' === role;

			withOwnFocus( function () {
				State.updateBlock( notificationId, key, adding ? { _else: true } : { _else: false, else: '' } );
			}, function () {
				var target = adding
					? document.getElementById( blockEditorId( notificationId, key, 'else' ) + '-label' )
					: document.querySelector( shellSelector + ' [data-block-key="' + safeId( key ) + '"] [data-role="block-else-add"]' );
				var tiny = adding ? Editors.visual( blockEditorId( notificationId, key, 'else' ) ) : null;

				if ( tiny ) {
					tiny.focus();
				} else if ( target && 'BUTTON' === target.tagName ) {
					target.focus();
				} else if ( adding ) {
					var textarea = document.getElementById( blockEditorId( notificationId, key, 'else' ) );

					if ( textarea ) {
						textarea.focus();
					}
				}
			} );

			return true;
		}

		if ( 'condition-add' === role || 'condition-remove' === role ) {
			var next = ConditionsEditor.reduce( blockConditionsValue( block ), event, blockConditionsOptions( notificationId, block ) );

			if ( next ) {
				State.updateBlock( notificationId, key, { conditions: next.conditions } );
			}

			return true;
		}

		return false;
	}

	/**
	 * Modifiche dentro un blocco (NB-005): nome (con i `{if:…}` del corpo aggiornati) e condizioni.
	 *
	 * @return {boolean} Se l'evento riguardava un blocco.
	 */
	function handleBlockChange( event, role, notificationId ) {
		var blockShell = event.target.closest( '[data-block-key]' );
		var key = blockShell ? blockShell.getAttribute( 'data-block-key' ) : null;
		var block = key ? State.block( notificationId, key ) : null;

		if ( ! block ) {
			return false;
		}

		if ( 'block-name' === role ) {
			var oldName = block.name;
			var newName = LFN.blockName( event.target.value );

			event.target.value = newName;

			if ( newName === oldName ) {
				return true;
			}

			State.updateBlock( notificationId, key, { name: newName } );

			if ( '' !== oldName && '' !== newName ) {
				Editors.replace( bodyId( notificationId ), '{if:' + oldName + '}', '{if:' + newName + '}' );
			}

			Editors.warn( bodyId( notificationId ), State.get( notificationId ).body );
			return true;
		}

		var changed = ConditionsEditor.reduce( blockConditionsValue( block ), event, blockConditionsOptions( notificationId, block ) );

		if ( changed ) {
			State.updateBlock( notificationId, key, 'cond-logic' === role ? { cond_logic: changed.logic } : { conditions: changed.conditions } );
		}

		return true;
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

		// NB-003 — menu "Insert field".
		var opener = event.target.closest( '[data-role="insert-open"]' );
		var item = event.target.closest( '[data-role="insert-item"]' );

		if ( opener ) {
			if ( 'true' === opener.getAttribute( 'aria-expanded' ) ) {
				InsertMenu.close( opener, true );
			} else {
				InsertMenu.open( opener );
			}

			return;
		}

		if ( item && notificationId ) {
			var wrapper = item.closest( '.logicoo-form-notification-insert' );

			InsertMenu.close( wrapper.querySelector( '[data-role="insert-open"]' ), false );
			Editors.insert( wrapper.getAttribute( 'data-editor' ), item.getAttribute( 'data-tag' ) );
			return;
		}

		if ( ! notificationId ) {
			return;
		}

		var notification = State.get( notificationId );

		if ( ! notification ) {
			return;
		}

		if ( 'block-add' === role ) {
			var added = null;

			// Fuoco sul nome del blocco nuovo, dopo il ridisegno.
			withOwnFocus( function () {
				added = State.addBlock( notificationId );
			}, function () {
				var input = added ? document.querySelector( '[data-notification-id="' + safeId( notificationId ) + '"] [data-block-key="' + safeId( added._key ) + '"] [data-role="block-name"]' ) : null;

				if ( input ) {
					input.focus();
					input.select();
				}
			} );
			return;
		}

		if ( handleBlockClick( event, role, notificationId ) ) {
			return;
		}

		if ( 'condition-add' === role || 'condition-remove' === role ) {
			var next = ConditionsEditor.reduce( conditionsValue( notification ), event, conditionsOptions( notification ) );

			if ( next ) {
				State.update( notificationId, 'conditions', next.conditions );
			}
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

		// NB-001, NB-005 — corpo e testi dei blocchi tornano nello stato senza ridisegno (anche dal `<textarea>` di ripiego).
		if ( 'body' === role || 'block-text' === role ) {
			Editors.sync( event.target.id );
			return;
		}

		if ( handleBlockChange( event, role, notificationId ) ) {
			return;
		}

		if ( 'to' === role || 'cc' === role || 'bcc' === role || 'reply_to' === role || 'subject' === role || 'attach_files' === role || 'send_on' === role || 'language' === role ) {
			State.update( notificationId, role, event.target.value );
			return;
		}

		if ( 'attach_pdf' === role || 'ics_enabled' === role || 'ics_link' === role ) {
			State.update( notificationId, role, event.target.checked );
			return;
		}

		if ( -1 !== ICS_TEXT_KEYS.indexOf( role ) ) {
			State.update( notificationId, role, event.target.value );
			return;
		}

		if ( 'ics_duration' === role ) {
			State.update( notificationId, role, icsDuration( event.target.value ) );
			return;
		}

		var changed = ConditionsEditor.reduce( conditionsValue( notification ), event, conditionsOptions( notification ) );

		if ( ! changed ) {
			return;
		}

		if ( 'cond-logic' === role ) {
			State.update( notificationId, 'cond_logic', changed.logic );
			return;
		}

		State.update( notificationId, 'conditions', changed.conditions );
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
		container.addEventListener( 'keydown', function ( event ) {
			InsertMenu.keydown( event );
		} );

		// Un clic fuori dal menu "Insert field" lo chiude.
		document.addEventListener( 'click', function ( event ) {
			if ( ! event.target.closest || ! event.target.closest( '.logicoo-form-notification-insert' ) ) {
				InsertMenu.closeAll( null );
			}
		} );

		// Il valore dell'editor ancora in attesa entra nel JSON prima del salvataggio del form.
		document.addEventListener( 'submit', function () {
			Editors.syncAll();
		}, true );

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
	LFN.normalize = normalize;
	LFN.renderIcs = renderIcs;
	LFN.renderLanguage = renderLanguage;
	LFN.renderBodyZone = renderBodyZone;
	LFN.Editors = Editors;
	LFN.renderBlockMeta = renderBlockMeta;
} )( window.LogicooFormNotifications, window.LogicooFormNotificationsData || { fields: [], i18n: {} } );
