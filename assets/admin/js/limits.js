/**
 * Meta box "Limiti di invio" — repeater interamente client-side.
 *
 * Stesso approccio pragmatico di `assets/admin/js/notifications.js` (LI-XXX,
 * docs/ARCHITECTURE.md §14.8): stato in memoria sincronizzato in un
 * `<textarea hidden>` ad ogni modifica, salvato con il normale invio del
 * form di modifica post di WordPress — nessun meccanismo AJAX separato,
 * nessuna dipendenza dal namespace `window.LogicooFormNotifications`/
 * `window.LogicooFormBuilder` (modulo autonomo).
 */
window.LogicooFormLimits = window.LogicooFormLimits || {};

( function ( LFL, cfg ) {
	'use strict';

	var TYPES = [
		[ 'ip', 'typeIp' ],
		[ 'session', 'typeSession' ],
		[ 'account', 'typeAccount' ],
		[ 'total_count', 'typeTotalCount' ],
		[ 'cumulative_value', 'typeCumulativeValue' ]
	];

	var TYPES_WITH_MAX_TOTAL = [ 'ip', 'session', 'account', 'total_count' ];

	var TYPE_HELP = {
		ip: 'ipHelp',
		session: 'sessionHelp',
		account: 'accountHelp',
		total_count: 'totalCountHelp',
		cumulative_value: 'cumulativeValueHelp'
	};

	// A-03: escape unico dell'admin (`escape.js`, dipendenza dichiarata di questo script).
	var escapeHtml = window.LogicooFormEscape.html;
	var escapeAttr = window.LogicooFormEscape.attr;

	function isKnownType( type ) {
		return TYPES.some( function ( t ) { return t[ 0 ] === type; } );
	}

	// P-01: un tipo sconosciuto salvato nel form resta com'è (mai convertito in `ip`); solo un tipo
	// assente o malformato diventa `ip`.
	function normalizeType( type ) {
		if ( isKnownType( type ) ) {
			return type;
		}

		return 'string' === typeof type && /^[a-z0-9_-]{1,64}$/.test( type ) ? type : 'ip';
	}

	function randomId() {
		return 'limit_' + Math.floor( Math.random() * 99999 );
	}

	function emptyRule() {
		return {
			id: randomId(),
			type: 'ip',
			enabled: true,
			max_total: null,
			source_field_id: '',
			threshold: null,
			message: ''
		};
	}

	function normalize( parsed ) {
		if ( ! Array.isArray( parsed ) ) {
			return [];
		}

		return parsed.map( function ( item ) {
			var rule = emptyRule();

			if ( item && 'object' === typeof item ) {
				rule.id = 'string' === typeof item.id && item.id ? item.id : rule.id;
				rule.type = normalizeType( item.type );
				rule.enabled = Boolean( item.enabled );
				rule.max_total = 'number' === typeof item.max_total ? item.max_total : ( item.max_total ? parseInt( item.max_total, 10 ) : null );
				rule.source_field_id = 'string' === typeof item.source_field_id ? item.source_field_id : '';
				rule.threshold = null === item.threshold || undefined === item.threshold ? null : String( item.threshold );
				rule.message = 'string' === typeof item.message ? item.message : '';
			}

			return rule;
		} );
	}

	var State = {
		data: [],
		textareaEl: null,

		init: function () {
			this.textareaEl = document.getElementById( 'logicoo-form-limits-structure' );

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
		},

		add: function () {
			this.data.push( emptyRule() );
			this.notify();
		},

		remove: function ( id ) {
			this.data = this.data.filter( function ( rule ) {
				return rule.id !== id;
			} );
			this.notify();
		},

		get: function ( id ) {
			return this.data.filter( function ( rule ) {
				return rule.id === id;
			} )[ 0 ] || null;
		},

		update: function ( id, key, value ) {
			var rule = this.get( id );

			if ( ! rule ) {
				return;
			}

			rule[ key ] = value;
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

	function typeOptionsHtml( selectedType ) {
		var unknown = isKnownType( selectedType )
			? ''
			: '<option value="' + escapeAttr( selectedType ) + '" selected>' + escapeHtml( cfg.i18n.typeUnknown.replace( '%s', selectedType ) ) + '</option>';

		return unknown + TYPES
			.map( function ( t ) {
				var selected = t[ 0 ] === selectedType ? ' selected' : '';
				return '<option value="' + t[ 0 ] + '"' + selected + '>' + escapeHtml( cfg.i18n[ t[ 1 ] ] ) + '</option>';
			} )
			.join( '' );
	}

	function renderTypeSpecificFields( rule ) {
		if ( TYPES_WITH_MAX_TOTAL.indexOf( rule.type ) !== -1 ) {
			return (
				'<label class="logicoo-form-limit-field">' +
					'<span>' + escapeHtml( cfg.i18n.maxTotalLabel ) + '</span>' +
					'<input type="number" min="1" step="1" data-role="max_total" value="' + ( null === rule.max_total ? '' : escapeAttr( String( rule.max_total ) ) ) + '">' +
				'</label>'
			);
		}

		if ( 'cumulative_value' === rule.type ) {
			return (
				'<label class="logicoo-form-limit-field">' +
					'<span>' + escapeHtml( cfg.i18n.sourceFieldLabel ) + '</span>' +
					( ( cfg.fields || [] ).length
						? '<select data-role="source_field_id"><option value="">' + escapeHtml( cfg.i18n.sourceFieldNone ) + '</option>' + fieldOptionsHtml( rule.source_field_id ) + '</select>'
						: '<p class="logicoo-form-limit-hint">' + escapeHtml( cfg.i18n.noFields ) + '</p>' ) +
				'</label>' +
				'<label class="logicoo-form-limit-field">' +
					'<span>' + escapeHtml( cfg.i18n.thresholdLabel ) + '</span>' +
					'<input type="text" inputmode="decimal" data-role="threshold" value="' + ( null === rule.threshold ? '' : escapeAttr( rule.threshold ) ) + '">' +
				'</label>'
			);
		}

		return '';
	}

	function renderRule( rule, index ) {
		var helpKey = isKnownType( rule.type ) ? TYPE_HELP[ rule.type ] : 'unknownHelp';

		return (
			'<div class="logicoo-form-limit-card" data-limit-id="' + escapeAttr( rule.id ) + '">' +
				'<div class="logicoo-form-limit-header">' +
					'<h3>' + escapeHtml( cfg.i18n.ruleTitle ) + ' ' + ( index + 1 ) + '</h3>' +
					'<button type="button" class="button-link-delete" data-role="rule-remove" aria-label="' + escapeAttr( cfg.i18n.deleteRule ) + '">' + escapeHtml( cfg.i18n.deleteRule ) + '</button>' +
				'</div>' +
				'<label class="logicoo-form-limit-checkbox">' +
					'<input type="checkbox" data-role="enabled"' + ( rule.enabled ? ' checked' : '' ) + '> ' + escapeHtml( cfg.i18n.enabledLabel ) +
				'</label>' +
				'<label class="logicoo-form-limit-field">' +
					'<span>' + escapeHtml( cfg.i18n.typeLabel ) + '</span>' +
					'<select data-role="type">' + typeOptionsHtml( rule.type ) + '</select>' +
				'</label>' +
				( helpKey ? '<p class="logicoo-form-limit-hint">' + escapeHtml( cfg.i18n[ helpKey ] ) + '</p>' : '' ) +
				renderTypeSpecificFields( rule ) +
				'<label class="logicoo-form-limit-field">' +
					'<span>' + escapeHtml( cfg.i18n.messageLabel ) + '</span>' +
					'<textarea data-role="message" rows="2">' + escapeHtml( rule.message ) + '</textarea>' +
					'<small>' + escapeHtml( cfg.i18n.messageHint ) + '</small>' +
				'</label>' +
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
		var listEl = document.getElementById( 'logicoo-form-limits-list' );

		if ( ! listEl ) {
			return;
		}

		listEl.innerHTML = State.data.length
			? State.data.map( renderRule ).join( '' )
			: '';
	}

	function findRuleId( target ) {
		var card = target.closest( '[data-limit-id]' );
		return card ? card.getAttribute( 'data-limit-id' ) : null;
	}

	function handleClick( event ) {
		var role = event.target.getAttribute( 'data-role' );
		var ruleId = findRuleId( event.target );

		if ( 'rule-remove' === role && ruleId ) {
			if ( window.confirm( cfg.i18n.deleteConfirm ) ) { // eslint-disable-line no-alert
				State.remove( ruleId );
			}
		}
	}

	function handleChange( event ) {
		var role = event.target.getAttribute( 'data-role' );
		var ruleId = findRuleId( event.target );

		if ( ! ruleId ) {
			return;
		}

		var rule = State.get( ruleId );

		if ( ! rule ) {
			return;
		}

		if ( 'type' === role ) {
			State.update( ruleId, 'type', event.target.value );
			return;
		}

		if ( 'enabled' === role ) {
			State.update( ruleId, 'enabled', event.target.checked );
			return;
		}

		if ( 'max_total' === role ) {
			var maxTotal = parseInt( event.target.value, 10 );
			State.update( ruleId, 'max_total', isNaN( maxTotal ) ? null : maxTotal );
			return;
		}

		if ( 'source_field_id' === role ) {
			State.update( ruleId, 'source_field_id', event.target.value );
			return;
		}

		if ( 'threshold' === role ) {
			State.update( ruleId, 'threshold', '' === event.target.value ? null : event.target.value );
			return;
		}

		if ( 'message' === role ) {
			State.update( ruleId, 'message', event.target.value );
		}
	}

	function init() {
		var container = document.getElementById( 'logicoo-form-limits' );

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

		var addBtn = document.getElementById( 'logicoo-form-limits-add' );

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

	LFL.State = State;
} )( window.LogicooFormLimits, window.LogicooFormLimitsData || { fields: [], i18n: {} } );
