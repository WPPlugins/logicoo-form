/**
 * Formulario frontend — orchestratore dell'enhancement progressivo.
 *
 * Realizza la decisione di docs/ARCHITECTURE.md §4.12: al caricamento,
 * trasforma progressivamente il "form lungo unico" (markup di base emesso da
 * `Frontend\FormRenderer`, già completamente funzionante senza JavaScript)
 * in un wizard a step — nasconde tutte le pagine tranne la corrente, inserisce
 * i pulsanti Avanti/Indietro, aggiorna la barra di avanzamento, valida ogni
 * step lato client prima di consentire l'avanzamento (`validation.js`),
 * intercetta l'invio finale per instradarlo via AJAX invece del POST classico
 * (fallback automatico a quest'ultimo se `fetch`/`FormData` non sono
 * disponibili o se la richiesta di rete fallisce in modo irreversibile).
 *
 * Se questo script non viene eseguito (JavaScript disattivato, errore di
 * caricamento): nessuna di queste trasformazioni avviene, l'utente interagisce
 * con il form lungo di base, gestito interamente da
 * `Submission\ClassicSubmissionHandler` — nessuna pagina "persa".
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};
window.LogicooFormFrontend.pageGuards = window.LogicooFormFrontend.pageGuards || [];

( function ( LFF, data ) {
	'use strict';

	var i18n = ( data && data.i18n ) || {};

	/**
	 * ML-007 — i testi dell'interfaccia si leggono al momento dell'uso dal catalogo nella pagina
	 * (`[data-lf-ui-texts]`, `Frontend\PageTexts`), così vale anche la traduzione fatta da un traduttore della pagina dopo
	 * il caricamento; senza catalogo o con un testo vuoto resta quello ricevuto dal server. Gli altri script leggono lo
	 * stesso oggetto `i18n`, quindi vale anche per loro.
	 *
	 * @param {Object} texts Testi per chiave.
	 * @return {void}
	 */
	function readUiTextsFromPage( texts ) {
		if ( ! texts || texts.__lfFromPage || 'function' !== typeof Object.defineProperty ) {
			return;
		}

		Object.keys( texts ).forEach( function ( key ) {
			var fallback = texts[ key ];

			Object.defineProperty( texts, key, {
				configurable: true,
				enumerable: true,
				get: function () {
					var el   = document.querySelector( '[data-lf-ui-texts] [data-lf-ui="' + key + '"]' );
					var text = el ? el.textContent.trim() : '';

					return '' !== text ? text : fallback;
				},
				set: function ( value ) {
					fallback = value;
				},
			} );
		} );

		Object.defineProperty( texts, '__lfFromPage', { value: true } );
	}

	readUiTextsFromPage( i18n );

	/**
	 * M3c — frase già composta nel documento per un numero (e un totale): `Frontend\PageTexts::row_notices()` e
	 * `form_texts()`. Serve dove il testo va letto subito da uno screen reader o finisce in un attributo, che un traduttore
	 * nel browser non traduce in tempo o non traduce affatto; vuota se la pagina non l'ha (si usa la frase del server).
	 *
	 * @param {?Element} scope Contenitore in cui cercare (gruppo o form).
	 * @param {string}   key   Chiave del testo.
	 * @param {number}   n     Numero.
	 * @param {number=}  of    Totale.
	 * @return {string}
	 */
	LFF.pageVariant = function ( scope, key, n, of ) {
		if ( ! scope || 'function' !== typeof scope.querySelector ) {
			return '';
		}

		var selector = '.logicoo-form-page-texts [data-lf-variant="' + key + '"][data-lf-n="' + String( n ) + '"]' +
			( 'undefined' === typeof of ? ':not([data-lf-of])' : '[data-lf-of="' + String( of ) + '"]' );
		var el = scope.querySelector( selector );

		return el ? el.textContent.trim() : '';
	};

	/**
	 * M3c — testo per uno screen reader già nella lingua della pagina: un traduttore nel browser non deve riscriverlo
	 * (lo riscriverebbe uguale e lo screen reader lo leggerebbe due volte). Un testo che non viene dalla pagina (frase del
	 * server con un valore libero) resta traducibile. Senza traduttore l'attributo non cambia nulla.
	 *
	 * @param {?Element} el        Regione live o testo letto al fuoco.
	 * @param {boolean}  fromPage  Il testo viene dalla pagina (già tradotto).
	 * @return {void}
	 */
	/**
	 * M3c — esegue `callback` quando un traduttore nel browser ha tradotto `el` (al massimo 1,5 s), subito se la pagina non
	 * è tradotta. Riconosce il traduttore di Google (GTranslate gratuito, traduzione di Chrome) dalla classe che scrive su
	 * `<html>`. Serve per un testo arrivato dal server che uno screen reader leggerebbe subito (riquadro con il fuoco).
	 *
	 * @param {Element}  el       Testo appena inserito.
	 * @param {Function} callback Da eseguire una volta.
	 * @return {void}
	 */
	LFF.whenTranslated = function ( el, callback ) {
		var cls = String( document.documentElement.className || '' );

		if ( ! /(^|\s)translated-(ltr|rtl)(\s|$)/.test( cls ) || 'function' !== typeof window.MutationObserver ) {
			callback();
			return;
		}

		var done     = false;
		var observer = null;
		var timer    = null;

		function finish() {
			if ( done ) {
				return;
			}

			done = true;
			observer.disconnect();
			window.clearTimeout( timer );
			callback();
		}

		// La traduzione arriva a gruppi: dopo il primo cambiamento si lascia finire il gruppo.
		observer = new window.MutationObserver( function () {
			window.setTimeout( finish, 150 );
		} );
		observer.observe( el, { childList: true, subtree: true, characterData: true } );
		timer = window.setTimeout( finish, 1500 );
	};

	LFF.keepTranslated = function ( el, fromPage ) {
		if ( ! el || ! el.setAttribute ) {
			return;
		}

		if ( fromPage ) {
			el.setAttribute( 'translate', 'no' );
		} else {
			el.removeAttribute( 'translate' );
		}
	};

	// Attesa massima della risposta a un invio (M-08): poi il visitatore può riprovare, con la stessa chiave.
	var SUBMIT_TIMEOUT_MS = 30000;

	// Controller avviati, uno per contenitore `[data-logicoo-form]` (AP-011: `init()` idempotente).
	var controllers = [];

	/**
	 * Chiave di idempotenza di 128 bit (M-08, `Submission\IdempotencyStore`): generata qui e mai dal server,
	 * che con una cache di pagina darebbe la stessa chiave a più visitatori. Vuota senza `crypto` (il server
	 * accetta l'invio anche senza).
	 *
	 * @return {string}
	 */
	function newIdempotencyKey() {
		if ( ! window.crypto || ! window.crypto.getRandomValues ) {
			return '';
		}

		var bytes = new Uint8Array( 16 );
		window.crypto.getRandomValues( bytes );

		return Array.prototype.map.call( bytes, function ( byte ) {
			return ( '0' + byte.toString( 16 ) ).slice( -2 );
		} ).join( '' );
	}

	/**
	 * `fetch` con un tempo massimo: allo scadere la promessa è rifiutata con `{ timedOut: true }`.
	 *
	 * @param {string} url     Indirizzo.
	 * @param {Object} options Opzioni di `fetch`.
	 * @return {Promise<Response>}
	 */
	function fetchWithTimeout( url, options ) {
		if ( 'undefined' === typeof window.AbortController ) {
			return fetch( url, options );
		}

		var controller = new window.AbortController();
		var timedOut   = false;
		var timer      = window.setTimeout( function () {
			timedOut = true;
			controller.abort();
		}, SUBMIT_TIMEOUT_MS );

		options.signal = controller.signal;

		return fetch( url, options ).then(
			function ( response ) {
				window.clearTimeout( timer );

				return response;
			},
			function ( error ) {
				window.clearTimeout( timer );

				throw timedOut ? { timedOut: true } : error;
			}
		);
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {Object[]}
	 */
	function parseFieldConfig( rootEl ) {
		var raw = rootEl.getAttribute( 'data-lf-fields' );

		if ( ! raw ) {
			return [];
		}

		try {
			var parsed = JSON.parse( raw );

			return Array.isArray( parsed ) ? parsed : [];
		} catch ( error ) {
			return [];
		}
	}

	/**
	 * PC-004 — cancello di una pagina scritto dal server (`FormStructure::page_gate()`); la pagina di revisione
	 * (RD-002) e ogni pagina senza condizioni non ne hanno.
	 *
	 * @param {HTMLElement} pageEl `<section>` della pagina.
	 * @return {Object|null}
	 */
	function parsePageGate( pageEl ) {
		var raw = pageEl.getAttribute( 'data-lf-page-conditions' );

		if ( ! raw ) {
			return null;
		}

		try {
			var parsed = JSON.parse( raw );

			return parsed && 'object' === typeof parsed && Array.isArray( parsed.conditions ) ? parsed : null;
		} catch ( error ) {
			return null;
		}
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @constructor
	 */
	function Controller( rootEl ) {
		this.root = rootEl;
		this.form = rootEl.querySelector( '.logicoo-form-form' );

		if ( ! this.form ) {
			return;
		}

		// RP — configurazione di primo livello; `fieldConfigs` è la forma espansa per le righe presenti
		// (`refreshFieldConfigs()`), uguale alla prima in un form senza gruppi.
		this.baseFieldConfigs = parseFieldConfig( rootEl );
		this.fieldConfigs     = [];
		this.fieldsById       = {};
		this.refreshFieldConfigs();

		this.pages           = Array.prototype.slice.call( rootEl.querySelectorAll( '.logicoo-form-page' ) );
		this.currentPageIndex = 0;
		// PC-004 — cancello di ogni pagina (`data-lf-page-conditions`, `null` senza condizioni) e sua visibilità corrente.
		this.pageGates        = this.pages.map( parsePageGate );
		this.visiblePages     = this.pages.map( function () {
			return true;
		} );
		this.progressEl       = rootEl.querySelector( '[data-logicoo-form-progress]' );
		this.progressBarEl    = rootEl.querySelector( '[data-logicoo-form-progress-bar]' );
		this.progressTextEl   = rootEl.querySelector( '[data-logicoo-form-progress-text]' );
		this.navEl            = rootEl.querySelector( '[data-logicoo-form-nav]' );
		this.submitButton     = rootEl.querySelector( '[data-logicoo-form-submit]' );
		this.recaptchaEl       = rootEl.querySelector( '[data-logicoo-form-recaptcha]' );
		this.ajaxNoticeEl      = rootEl.querySelector( '[data-logicoo-form-ajax-notice]' );
		this.lastInputValues   = new WeakMap(); // VE-006, `onFieldChange()`.
		this.submitDefaultLabel = this.submitButton ? this.submitButton.textContent : '';
		this.prevButton        = null;
		this.nextButton         = null;
		this.progressType       = rootEl.getAttribute( 'data-progress-type' ) || 'percent';
		this.progressEnabled    = '1' === rootEl.getAttribute( 'data-progress-enabled' );
		this.nextText           = ( this.navEl && this.navEl.getAttribute( 'data-next-text' ) ) || i18n.next || 'Next';
		this.prevText           = ( this.navEl && this.navEl.getAttribute( 'data-prev-text' ) ) || i18n.prev || 'Back';
		this.fullSubmitWidth    = !! ( this.navEl && '1' === this.navEl.getAttribute( 'data-full-submit' ) );
		this.fullNextWidth      = !! ( this.navEl && '1' === this.navEl.getAttribute( 'data-full-next' ) );
		this.pageTransition     = rootEl.getAttribute( 'data-page-transition' ) || 'none';
		this.sending            = false;
		this.sent               = rootEl.classList.contains( 'logicoo-form--sent' );
		this.idempotencyInput   = null;

		this.init();
	}

	Controller.prototype.init = function () {
		this.setupIdempotencyKey();
		this.initFieldModules( this.root );

		// RP — gruppi ripetibili: azioni sulle righe (dopo i moduli dei campi, prima di condizioni e riepilogo).
		if ( window.LogicooFormFrontend.Repeater ) {
			LFF.Repeater.init( this );
		}

		if ( window.LogicooFormFrontend.Recaptcha ) {
			LFF.Recaptcha.init( this.root );
		}

		if ( this.pages.length > 1 ) {
			this.setupWizard();
		}

		/*
		 * Salva e Continua (SV-XXX, docs/ARCHITECTURE.md §19.9) dopo
		 * `setupWizard()`: `SaveContinue.init()` inserisce il pulsante subito
		 * prima di "Invia" (`injectButton()`, save-continue.js), e l'ordine nel
		 * DOM deve essere `[Indietro, Salva e continua, Avanti, Invia]` — la
		 * regola 30/70 di `base.css` usa un selettore di fratello successivo
		 * (`~ .logicoo-form-button--next` / `~ .logicoo-form-button--submit`).
		 * Se "Indietro"/"Avanti" (creati da `setupWizard()`) non esistessero
		 * ancora, finirebbero dopo "Salva e continua". Prefill e posizionamento
		 * sulla pagina ripresa (`init()`/`goToResumedPage()`) vengono prima di
		 * `applyConditions()`/`applyCalculations()` sotto.
		 */
		if ( window.LogicooFormFrontend.SaveContinue ) {
			LFF.SaveContinue.init( this );
			LFF.SaveContinue.goToResumedPage( this );
		}

		this.applyConditions();
		this.applyCalculations();

		if ( window.LogicooFormFrontend.Summary ) {
			LFF.Summary.init( this );
		}

		this.form.addEventListener( 'input', this.onFieldChange.bind( this ) );
		this.form.addEventListener( 'change', this.onFieldChange.bind( this ) );
		this.form.addEventListener( 'submit', this.onSubmit.bind( this ) );
		// VE-004 — le voci del riepilogo (browser, AJAX o server) portano il fuoco al campo.
		this.root.addEventListener( 'click', this.onErrorLinkClick.bind( this ) );

		controllers.push( this );

		// AP-011: un addon sa che il form è pronto, anche se inserito dopo il caricamento.
		this.emit( 'ready', {} );
	};

	/**
	 * Evento `logicoo-form:{name}` sul contenitore del form, con `formId` nel dettaglio (AP-011, QC-016). Il core lo
	 * emette e basta: nessun dato dei campi.
	 *
	 * @param {string} name   Nome dell'evento, senza prefisso.
	 * @param {Object} detail Dati in più del dettaglio.
	 * @return {void}
	 */
	Controller.prototype.emit = function ( name, detail ) {
		if ( 'function' !== typeof window.CustomEvent ) {
			return;
		}

		var full = { formId: String( this.root.getAttribute( 'data-form-id' ) || '' ) };

		Object.keys( detail ).forEach( function ( key ) {
			full[ key ] = detail[ key ];
		} );

		this.root.dispatchEvent( new window.CustomEvent( 'logicoo-form:' + name, { bubbles: true, detail: full } ) );
	};

	/**
	 * Moduli dei campi su un contenitore: il form all'avvio, poi ogni riga aggiunta a un gruppo (`initIn()`
	 * idempotente, docs/ARCHITECTURE.md §31.4).
	 *
	 * @param {HTMLElement} container Contenitore da avviare.
	 * @return {void}
	 */
	Controller.prototype.initFieldModules = function ( container ) {
		[ 'NativeSelectGuard', 'FileUpload', 'QuantityStepper', 'RatingField', 'SignatureField', 'SelectSearch' ].forEach( function ( name ) {
			if ( LFF[ name ] ) {
				LFF[ name ][ container === this.root ? 'init' : 'initIn' ]( container );
			}
		}, this );

		if ( LFF.DateField ) {
			LFF.DateField[ container === this.root ? 'init' : 'initIn' ]( container, this.fieldConfigs );
		}

		// BK-024: posti rimasti, solo per i campi di primo livello (i campi con posti non stanno nei gruppi).
		if ( LFF.Places && container === this.root ) {
			LFF.Places.init( this.root, this.baseFieldConfigs );
		}
	};

	/**
	 * RP — ricalcola la forma espansa della configurazione dalle righe presenti nel DOM (`repeater-expand.js`).
	 *
	 * @return {void}
	 */
	Controller.prototype.refreshFieldConfigs = function () {
		var rows = {};

		if ( LFF.RepeaterExpand ) {
			Array.prototype.forEach.call( this.root.querySelectorAll( '[data-lf-repeater]' ), function ( groupEl ) {
				var input = groupEl.querySelector( '[data-lf-rows]' );

				rows[ groupEl.getAttribute( 'data-lf-repeater' ) ] = input ? LFF.RepeaterExpand.parseRowKeys( input.value ) : [];
			} );
		}

		this.fieldConfigs = LFF.RepeaterExpand ? LFF.RepeaterExpand.expand( this.baseFieldConfigs, rows ) : this.baseFieldConfigs;
		this.fieldsById   = {};

		this.fieldConfigs.forEach(
			function ( field ) {
				this.fieldsById[ field.id ] = field;
			}.bind( this )
		);
	};

	/**
	 * RP — dopo un'aggiunta, rimozione o spostamento di righe: configurazione, moduli della riga nuova, condizioni,
	 * calcoli e riepilogo.
	 *
	 * @param {HTMLElement|null} [rowEl] Riga appena aggiunta, da avviare.
	 * @return {void}
	 */
	Controller.prototype.onRowsChanged = function ( rowEl ) {
		this.refreshFieldConfigs();

		if ( rowEl ) {
			this.initFieldModules( rowEl );
		}

		this.onFieldChange();
	};

	/**
	 * Campo nascosto con la chiave di idempotenza (M-08): la stessa chiave accompagna ogni nuovo tentativo dello
	 * stesso invio e cambia solo dopo un invio riuscito.
	 *
	 * @return {void}
	 */
	Controller.prototype.setupIdempotencyKey = function () {
		var key = newIdempotencyKey();

		if ( '' === key ) {
			return;
		}

		this.idempotencyInput       = document.createElement( 'input' );
		this.idempotencyInput.type  = 'hidden';
		this.idempotencyInput.name  = 'logicoo_form_idempotency_key';
		this.idempotencyInput.value = key;
		this.form.appendChild( this.idempotencyInput );
	};

	/**
	 * Un solo punto di aggancio per `input`/`change` invece di più handler
	 * separati: `applyConditions()`/`applyCalculations()`/il riepilogo (RD-001)
	 * leggono tutti lo stesso `LFF.Validation.collectValues()`/DOM ad ogni
	 * evento — un solo giro di lettura invece di tre.
	 * Il riepilogo legge per ultimo, dopo che condizioni e calcolo hanno già
	 * aggiornato visibilità/output del Totale nello stesso giro.
	 *
	 * @return {void}
	 */
	Controller.prototype.onFieldChange = function ( event ) {
		// QC-016: primo `input`/`change` dell'istanza (per esempio l'avvio del timer di un quiz).
		if ( ! this.interacted ) {
			this.interacted = true;
			this.emit( 'first-interaction', {} );
		}

		this.applyConditions();
		this.applyCalculations();

		if ( window.LogicooFormFrontend.Summary ) {
			LFF.Summary.apply( this );
		}

		// VE-006 — il `change` di un campo di testo arriva quando il controllo perde il fuoco, anche dopo un esito AJAX
		// che sposta il fuoco sul riquadro: ricontrollarlo lì toglierebbe un errore che conosce solo il server (password
		// diverse, valore già usato). Si salta solo se il valore è quello già visto con l'ultimo `input`; un addon che
		// imposta il valore e invia solo `change` viene ricontrollato.
		var target = event && event.target;

		if ( target && isTextEntry( target ) ) {
			if ( 'input' === event.type ) {
				this.lastInputValues.set( target, target.value );
			} else if ( 'change' === event.type && this.lastInputValues.has( target ) && this.lastInputValues.get( target ) === target.value ) {
				return;
			}
		}

		this.refreshLiveErrors( target );
	};

	/**
	 * VE-006 — un campo che mostra un errore si ricontrolla mentre lo si modifica: il messaggio sparisce appena il
	 * valore è valido, o cambia testo se cambia l'errore, senza annunci (nessuna regione live). Un campo senza errori
	 * mostrati non si controlla (nessun errore prematuro); il riepilogo resta fino al tentativo successivo.
	 *
	 * @param {EventTarget|null} target Controllo modificato.
	 * @return {void}
	 */
	Controller.prototype.refreshLiveErrors = function ( target ) {
		var col = target && target.closest ? target.closest( '[data-logicoo-form-field]' ) : null;

		if ( ! col || ! this.form.contains( col ) ) {
			return;
		}

		var wrapper = ownElement( col, '.logicoo-form-field--invalid' );

		if ( ! wrapper ) {
			return;
		}

		if ( window.LogicooFormFrontend.Validation ) {
			Array.prototype.forEach.call( col.querySelectorAll( '[data-lf-required-choice]' ), LFF.Validation.syncRequiredChoice );
		}

		var messages = [];

		Array.prototype.forEach.call( col.querySelectorAll( 'input, select, textarea' ), function ( control ) {
			if ( control.closest( '[data-logicoo-form-field]' ) !== col || ! control.validity || control.validity.valid ) {
				return;
			}

			var message = LFF.ErrorTexts ? LFF.ErrorTexts.messageFor( control, i18n.errorDefault ) : '';

			if ( '' !== message && -1 === messages.indexOf( message ) ) {
				messages.push( message );
			}
		} );

		if ( ! messages.length ) {
			this.clearErrorsIn( col );

			return;
		}

		var messageEl = ownElement( col, '.logicoo-form-field-error' );

		if ( messageEl && isCoreErrorId( messageEl.id ) && messageEl.textContent !== messages.join( ' ' ) ) {
			messageEl.textContent = messages.join( ' ' );
		}
	};

	Controller.prototype.setupWizard = function () {
		var controller = this;

		this.pages.forEach( function ( page, index ) {
			page.hidden = 0 !== index;
		} );

		this.prevButton = document.createElement( 'button' );
		this.prevButton.type = 'button';
		this.prevButton.className = 'logicoo-form-button logicoo-form-button--prev';
		this.prevButton.textContent = this.prevText;
		this.prevButton.addEventListener( 'click', function () {
			controller.goTo( controller.siblingVisiblePage( -1 ) );
		} );

		this.nextButton = document.createElement( 'button' );
		this.nextButton.type = 'button';
		this.nextButton.className = 'logicoo-form-button logicoo-form-button--next';
		this.nextButton.textContent = this.nextText;
		this.nextButton.addEventListener( 'click', function () {
			controller.advance();
		} );

		if ( this.navEl && this.submitButton ) {
			this.navEl.insertBefore( this.nextButton, this.submitButton );
			this.navEl.insertBefore( this.prevButton, this.nextButton );
		}

		if ( this.progressEl && this.progressEnabled ) {
			this.progressEl.hidden = false;
		}

		if ( this.progressBarEl ) {
			this.progressBarEl.setAttribute( 'role', 'progressbar' );
			this.progressBarEl.setAttribute( 'aria-valuemin', '1' );
			this.progressBarEl.setAttribute( 'aria-valuemax', String( this.pages.length ) );

			// Nome fisso ("cos'è"); la frase visibile va in aria-valuetext ("a che punto"), così non si legge due volte.
			this.progressBarEl.setAttribute( 'aria-label', i18n.progressLabel || 'Form progress' );
		}

		this.updateWizardUi();
	};

	/**
	 * Passa alla pagina successiva solo se la pagina corrente è valida e ogni
	 * "guardia di pagina" registrata (`LFF.pageGuards`, vedi sotto) consente
	 * di proseguire. Una guardia riceve (pagina, form) e restituisce
	 * `true`/`false` oppure una Promise che si risolve in uno dei due — usata
	 * dagli addon per condizioni asincrone (es. conferma di un pagamento su una
	 * pagina non finale). Senza guardie il passaggio resta sincrono.
	 *
	 * @return {void}
	 */
	Controller.prototype.advance = function () {
		var controller = this;
		var page       = this.pages[ this.currentPageIndex ];

		if ( window.LogicooFormFrontend.Validation && ! this.checkScope( page ) ) {
			return;
		}

		var guards = LFF.pageGuards || [];

		if ( ! guards.length ) {
			this.goTo( this.siblingVisiblePage( 1 ) );
			return;
		}

		if ( this.advancing ) {
			return;
		}

		this.advancing = true;

		if ( this.nextButton ) {
			this.nextButton.disabled = true;
		}

		var chain = Promise.resolve( true );

		guards.forEach( function ( guard ) {
			chain = chain.then( function ( allowed ) {
				return allowed ? guard( page, controller.form ) : false;
			} );
		} );

		chain.catch( function () {
			return false;
		} ).then( function ( allowed ) {
			controller.advancing = false;

			if ( controller.nextButton ) {
				controller.nextButton.disabled = false;
			}

			if ( allowed && controller.pages[ controller.currentPageIndex ] === page ) {
				controller.goTo( controller.siblingVisiblePage( 1 ) );
			}
		} );
	};

	/**
	 * PC-004 — indice della prima pagina visibile dopo (`step` 1) o prima (`step` -1) della corrente; -1 se non ce
	 * n'è (per `goTo()` un indice fuori intervallo non fa nulla).
	 *
	 * @param {number} step 1 oppure -1.
	 * @return {number}
	 */
	Controller.prototype.siblingVisiblePage = function ( step ) {
		for ( var i = this.currentPageIndex + step; i >= 0 && i < this.pages.length; i += step ) {
			if ( this.visiblePages[ i ] ) {
				return i;
			}
		}

		return -1;
	};

	/**
	 * PC-004 — ricalcola quali pagine sono visibili con i valori correnti (stesso motore dei campi,
	 * `LFF.Conditions.isPageVisible()`).
	 *
	 * @param {Object} values Valori correnti, indicizzati per id di campo.
	 * @return {boolean} Se la visibilità di almeno una pagina è cambiata.
	 */
	Controller.prototype.refreshPageVisibility = function ( values ) {
		var fieldsById = this.fieldsById;
		var changed    = false;
		var visible    = this.pageGates.map( function ( gate ) {
			return ! gate || LFF.Conditions.isPageVisible( gate, fieldsById, values );
		} );

		visible.forEach( function ( isVisible, index ) {
			changed = changed || isVisible !== this.visiblePages[ index ];
		}, this );

		this.visiblePages = visible;

		return changed;
	};

	/**
	 * PC-007 — porta il form alla pagina `index` o, se è nascosta, alla prima visibile dopo di essa (altrimenti
	 * all'ultima visibile prima). Usata dalla ripresa di una bozza e da `restoreState()` (QC-016), con i valori già
	 * nei campi.
	 *
	 * @param {number} index Indice di pagina salvato (0-based).
	 * @return {void}
	 */
	Controller.prototype.goToNearestVisible = function ( index ) {
		if ( this.pages.length < 2 || index < 0 || index >= this.pages.length ) {
			return;
		}

		var conditionsReady = window.LogicooFormFrontend.Conditions && window.LogicooFormFrontend.Validation;

		// Pulsanti e barra seguono anche quando la pagina di destinazione è già quella corrente.
		if ( conditionsReady && this.refreshPageVisibility( LFF.Validation.collectValues( this.form, this.fieldConfigs ) ) && this.prevButton ) {
			this.updateWizardUi();
		}

		var target = -1;

		for ( var i = index; i < this.pages.length && -1 === target; i++ ) {
			target = this.visiblePages[ i ] ? i : -1;
		}

		for ( var j = index - 1; j >= 0 && -1 === target; j-- ) {
			target = this.visiblePages[ j ] ? j : -1;
		}

		this.goTo( target );
	};

	/**
	 * @param {number} index Indice di pagina di destinazione (0-based).
	 * @return {void}
	 */
	Controller.prototype.goTo = function ( index ) {
		if ( index < 0 || index >= this.pages.length || index === this.currentPageIndex ) {
			return;
		}

		var oldPage = this.pages[ this.currentPageIndex ];
		var newPage = this.pages[ index ];

		this.currentPageIndex = index;

		this.animatePageChange( oldPage, newPage, function () {
			this.updateWizardUi();
			// AE-005 — dopo un errore AJAX il fuoco resta sull'esito (`onError()`), non va al titolo della pagina.
			if ( this.keepFocusOnPageChange ) {
				this.keepFocusOnPageChange = false;
			} else {
				this.focusPage( newPage );
			}

			/*
			 * RD-002: ricostruisce il contenuto della pagina di revisione solo
			 * quando il wizard vi entra effettivamente (mai ad ogni input/change
			 * come il box RD-001, costo trascurabile perché la navigazione tra
			 * pagine è un evento raro rispetto alla digitazione). Nessun effetto
			 * per un formulario senza pagina di revisione.
			 */
			if ( window.LogicooFormFrontend.Summary ) {
				LFF.Summary.onPageChange( this );
			}
		}.bind( this ) );
	};

	/**
	 * Anima il passaggio da `oldPage` a `newPage` con una dissolvenza quando
	 * `this.pageTransition` è "fade", poi invoca `onComplete`. Con transizione
	 * "none" (l'unica altra opzione), con `prefers-reduced-motion` attivo, o
	 * se le due pagine coincidono, il cambio resta l'istantaneo toggle di
	 * `hidden` — nessuna classe temporanea, nessun costo per i
	 * formulari a pagina singola o senza animazione configurata.
	 *
	 * @param {HTMLElement} oldPage    Pagina in uscita.
	 * @param {HTMLElement} newPage    Pagina in entrata.
	 * @param {Function}    onComplete Richiamata a transizione conclusa.
	 * @return {void}
	 */
	Controller.prototype.animatePageChange = function ( oldPage, newPage, onComplete ) {
		var reducedMotion = !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );

		if ( 'none' === this.pageTransition || reducedMotion ) {
			oldPage.hidden = true;
			newPage.hidden = false;
			onComplete();
			return;
		}

		var pagesContainer = oldPage.parentElement;

		newPage.hidden = false;

		/*
		 * Altezza esplicita sul contenitore prima che le due pagine diventino
		 * `position: absolute` (sotto, via CSS) e smettano quindi di
		 * contribuire alla sua altezza naturale — altrimenti il contenuto
		 * sottostante (barra di navigazione, progress bar) "salterebbe" verso
		 * l'alto per la durata della transizione.
		 */
		if ( pagesContainer ) {
			pagesContainer.style.height = Math.max( oldPage.offsetHeight, newPage.offsetHeight ) + 'px';
		}

		oldPage.classList.add( 'logicoo-form-page--transition-out', 'logicoo-form-page--transition-fade' );
		newPage.classList.add( 'logicoo-form-page--transition-in', 'logicoo-form-page--transition-fade' );

		/*
		 * Guardia contro la doppia esecuzione: sia `transitionend` sia il
		 * timer di sicurezza sotto possono richiamare `cleanup()` — deve
		 * accadere una volta sola indipendentemente da quale dei due arriva
		 * per primo (il caso normale è `transitionend`, il timer è solo una
		 * rete di sicurezza). Dichiarata prima del blocco `requestAnimationFrame`
		 * qui sotto perché quel blocco stesso la controlla: se il timer di
		 * sicurezza ha già ripulito tutto (rAF arrivato in ritardo, es. scheda
		 * passata in background) non deve rimettere `--transition-active` su
		 * pagine già ripristinate allo stato normale.
		 */
		var cleanedUp = false;

		/*
		 * Reflow sincrono forzato (`offsetWidth`) invece di un doppio
		 * `requestAnimationFrame`: su una pagina con un loop
		 * `requestAnimationFrame` già continuamente attivo (es. animazioni di
		 * sfondo di alcuni temi) due callback annidate possono non completarsi,
		 * e la dissolvenza non partirebbe mai (il cambio pagina passerebbe solo
		 * dalla rete di sicurezza a timer sotto). La lettura di `offsetWidth`
		 * costringe il browser a calcolare subito stile/layout con lo stato
		 * iniziale (`--transition-out`/`--transition-in`) già applicato,
		 * indipendentemente da quanti frame il browser riesce realmente a
		 * dipingere — nessuna dipendenza dalla schedulazione di `rAF`. Il
		 * singolo `requestAnimationFrame` che segue lascia solo un frame di paint
		 * prima dello stato "attivo" e non serve alla correttezza.
		 */
		void newPage.offsetWidth;

		requestAnimationFrame( function () {
			if ( cleanedUp ) {
				return;
			}
			oldPage.classList.add( 'logicoo-form-page--transition-active' );
			newPage.classList.add( 'logicoo-form-page--transition-active' );
		} );

		/*
		 * Handler nominato (non una funzione anonima) per poterlo rimuovere
		 * esplicitamente in `cleanup()` sotto — necessario perché non usa
		 * `{ once: true }` (vedi il commento sull'`addEventListener` poco
		 * sotto): senza una rimozione esplicita, ogni pagina riusata più volte
		 * come `newPage` (navigazione avanti/indietro ripetuta) accumulerebbe
		 * un listener mai rimosso ad ogni hop.
		 */
		var onTransitionEnd = function ( event ) {
			if ( event.target !== newPage ) {
				return;
			}
			cleanup();
		};

		var cleanup = function () {
			if ( cleanedUp ) {
				return;
			}
			cleanedUp = true;

			newPage.removeEventListener( 'transitionend', onTransitionEnd );

			oldPage.hidden = true;

			[ oldPage, newPage ].forEach( function ( page ) {
				page.classList.remove(
					'logicoo-form-page--transition-out',
					'logicoo-form-page--transition-in',
					'logicoo-form-page--transition-active',
					'logicoo-form-page--transition-fade'
				);
			} );

			if ( pagesContainer ) {
				pagesContainer.style.height = '';
			}

			onComplete();
		};

		/*
		 * Percorso normale: `transitionend` invece di un timer fisso, la
		 * durata reale della transizione resta dichiarata una sola volta in
		 * CSS (base.css), mai duplicata qui. **Filtro su `event.target`**:
		 * `transitionend` risale dai discendenti, e molti temi applicano
		 * transizioni proprie (hover/focus) a pulsanti e campi dentro la pagina,
		 * che chiuderebbero la dissolvenza in anticipo. Nessun
		 * `{ once: true }`: una transizione di un discendente consumerebbe
		 * l'unico listener; la rimozione esplicita in `cleanup()` sopra evita
		 * qualunque accumulo.
		 */
		newPage.addEventListener( 'transitionend', onTransitionEnd );

		/*
		 * Rete di sicurezza: se per qualunque motivo `transitionend` non
		 * scatta mai (il CSS del plugin non si carica per un problema di
		 * rete/cache/plugin di terzi, un browser che non supporta le
		 * transizioni CSS, una scheda in background il cui rendering viene
		 * sospeso dal browser stesso) il wizard non deve restare bloccato per
		 * sempre con la pagina uscente mai nascosta e la navigazione
		 * successiva rotta. Durata letta dal CSS realmente applicato (non
		 * duplicata a mano) più un margine di sicurezza; se il CSS non è
		 * proprio arrivato la durata calcolata è 0 e il recupero è quasi
		 * immediato.
		 */
		var cssDurations = getComputedStyle( newPage ).transitionDuration
			.split( ',' )
			.map( function ( d ) {
				return parseFloat( d ) * 1000 || 0;
			} );

		setTimeout( cleanup, Math.max.apply( null, cssDurations ) + 100 );
	};

	Controller.prototype.updateWizardUi = function () {
		var isFirst = -1 === this.siblingVisiblePage( -1 );
		var isLast  = -1 === this.siblingVisiblePage( 1 );

		/*
		 * PC-004 — posizione e totale contano solo le pagine visibili; la corrente conta sempre, anche se una
		 * condizione sbagliata (PC-003) l'ha nascosta mentre è aperta (resta mostrata finché non si naviga).
		 */
		var current = 0;
		var total   = 0;

		for ( var i = 0; i < this.pages.length; i++ ) {
			if ( this.visiblePages[ i ] || i === this.currentPageIndex ) {
				total += 1;
				current = i <= this.currentPageIndex ? total : current;
			}
		}

		if ( this.prevButton ) {
			this.prevButton.hidden = isFirst;

			/*
			 * "Indietro" diventa un link testuale (vedi base.css,
			 * `.logicoo-form-button--prev-link`) appena **una qualunque**
			 * delle due impostazioni "a larghezza piena" (Avanti/Invia) è
			 * attiva per il formulario — su **ogni** pagina del wizard, non
			 * solo su quella dove il pulsante affiancato è effettivamente a
			 * larghezza piena in quel momento: uno stile uniforme per
			 * "Indietro" dall'inizio alla fine del wizard, non un aspetto che
			 * cambia pagina per pagina in base a quale pulsante gli è accanto.
			 */
			this.prevButton.classList.toggle(
				'logicoo-form-button--prev-link',
				this.fullSubmitWidth || this.fullNextWidth
			);
		}

		if ( this.nextButton ) {
			this.nextButton.hidden = isLast;
		}

		if ( this.submitButton ) {
			this.submitButton.hidden = ! isLast;
		}

		if ( this.recaptchaEl ) {
			this.recaptchaEl.hidden = ! isLast;
		}

		var percent = Math.round( ( current / total ) * 100 );

		/*
		 * La barra non deve mai indicare "100%" prima che il form sia
		 * realmente inviato — solo `onSuccess()` sotto, dopo una submission riuscita, porta la
		 * barra al 100% reale. Sull'ultima pagina il calcolo sopra darebbe
		 * esattamente 100 (con una sola pagina visibile anche sulla prima), va
		 * quindi limitato a 99 finché l'invio non è confermato.
		 */
		if ( isLast ) {
			percent = 99;
		}

		if ( this.progressBarEl ) {
			this.progressBarEl.style.setProperty( '--lf-progress-percent', percent + '%' );
			this.progressBarEl.setAttribute( 'aria-valuemax', String( total ) );
			this.progressBarEl.setAttribute( 'aria-valuenow', String( current ) );
			this.progressBarEl.classList.toggle(
				'logicoo-form-progress-bar--shimmer',
				isFirst && 'percent' === this.progressType
			);
		}

		this.setProgressText( this.progressLabel( current, total, percent ) );
	};

	/**
	 * Frase dell'avanzamento secondo il tipo scelto nel form ("99%" o "Page 2 of 3").
	 *
	 * @param {number} current Pagina visibile corrente (da 1).
	 * @param {number} total   Pagine visibili.
	 * @param {number} percent Percentuale già calcolata.
	 * @return {string} Frase da mostrare e da leggere.
	 */
	Controller.prototype.progressLabel = function ( current, total, percent ) {
		if ( 'percent' === this.progressType ) {
			return ( i18n.progressPercent || '{percent}%' ).replace( '{percent}', String( percent ) );
		}

		// M3c — frase già nel documento (va anche in aria-valuetext, che un traduttore nel browser non traduce).
		return ( LFF.pageVariant && LFF.pageVariant( this.root, 'progressText', current, total ) ) ||
			( i18n.progressText || 'Page {current} of {total}' )
				.replace( '{current}', String( current ) )
				.replace( '{total}', String( total ) );
	};

	/**
	 * Stessa frase sulla riga visibile (se l'avanzamento è acceso) e in aria-valuetext della barra:
	 * i due valori non possono divergere (traccia PV, docs/ARCHITECTURE.md §42).
	 *
	 * @param {string} text Frase dell'avanzamento.
	 * @return {void}
	 */
	Controller.prototype.setProgressText = function ( text ) {
		if ( this.progressBarEl ) {
			this.progressBarEl.setAttribute( 'aria-valuetext', text );
		}

		if ( this.progressTextEl && this.progressEnabled ) {
			this.progressTextEl.textContent = text;
		}
	};

	/**
	 * Avanzamento dopo un invio riuscito: solo qui la barra arriva al 100% reale.
	 *
	 * @return {void}
	 */
	Controller.prototype.completeProgress = function () {
		if ( this.progressBarEl && this.pages.length > 1 ) {
			this.progressBarEl.style.setProperty( '--lf-progress-percent', '100%' );
		}

		// Il testo (tipo "percentuale") segue la barra invece di restare fermo al 99% dell'ultima pagina.
		if ( 'percent' === this.progressType ) {
			this.setProgressText( this.progressLabel( 0, 0, 100 ) );
		}
	};

	/**
	 * Sposta il focus sull'intestazione della nuova pagina (o sulla pagina
	 * stessa se priva di titolo) e la porta in vista — utenti
	 * screen-reader/tastiera vengono avvisati del cambio di contenuto.
	 *
	 * @param {HTMLElement} pageEl Elemento della pagina appena mostrata.
	 * @return {void}
	 */
	Controller.prototype.focusPage = function ( pageEl ) {
		pageEl.scrollIntoView( { behavior: 'smooth', block: 'start' } );

		var target = pageEl.querySelector( '.logicoo-form-page-title' ) || pageEl;

		if ( ! target.hasAttribute( 'tabindex' ) ) {
			target.setAttribute( 'tabindex', '-1' );
		}

		target.focus();
	};

	Controller.prototype.applyConditions = function () {
		if ( ! window.LogicooFormFrontend.Conditions || ! window.LogicooFormFrontend.Validation ) {
			return;
		}

		var values     = LFF.Validation.collectValues( this.form, this.fieldConfigs );
		var fieldsById = this.fieldsById;
		var root       = this.root;
		var controller = this;

		this.fieldConfigs.forEach( function ( field ) {
			var visible = LFF.Conditions.isFieldVisible( field, fieldsById, values );
			var wrapper = root.querySelector( '[data-logicoo-form-field="' + field.id + '"]' );

			if ( wrapper ) {
				wrapper.hidden = ! visible;
				setControlsDisabled( wrapper, ! visible );

				// VE-007 — un campo nascosto perde messaggio e attributi d'errore.
				if ( ! visible && wrapper.querySelector( '.logicoo-form-field--invalid' ) ) {
					controller.clearErrorsIn( wrapper );
				}
			}
		} );

		// PC-004 — una risposta che mostra o nasconde una pagina aggiorna subito pulsanti e barra.
		if ( this.refreshPageVisibility( values ) && this.prevButton ) {
			this.updateWizardUi();
		}
	};

	/**
	 * Un campo nascosto dalle condizioni non viene inviato (né nell'invio né
	 * nella bozza di "Salva e continua"): i suoi controlli sono disattivati,
	 * e il valore resta nel DOM per quando torna visibile. Difesa in più: il
	 * server ricalcola comunque la visibilità e scarta i campi nascosti.
	 * Si riattivano solo i controlli disattivati qui (attributo marcatore),
	 * mai quelli disattivati per altri motivi.
	 *
	 * @param {HTMLElement} wrapper  Contenitore del campo.
	 * @param {boolean}     disabled Se disattivare i controlli.
	 * @return {void}
	 */
	function setControlsDisabled( wrapper, disabled ) {
		var controls = wrapper.querySelectorAll( 'input, select, textarea' );

		for ( var i = 0; i < controls.length; i++ ) {
			var control = controls[ i ];

			if ( disabled && ! control.disabled ) {
				control.disabled = true;
				control.setAttribute( 'data-logicoo-form-cond-disabled', '' );
			} else if ( ! disabled && control.hasAttribute( 'data-logicoo-form-cond-disabled' ) ) {
				control.disabled = false;
				control.removeAttribute( 'data-logicoo-form-cond-disabled' );
			}
		}
	}

	/**
	 * SC-004/§15.5: blocco lato client (comodità, mai l'unico autorevole —
	 * `Fields\TotalField::validate()` resta il blocco server-side reale) per
	 * una quantità fuori da ogni fascia di un'opzione a scaglioni con
	 * `tier_overflow: 'block'`. `setCustomValidity()` segna il controllo non valido; il testo è `tier_overflow` del
	 * catalogo del campo Quantità (VE), mostrato sotto il campo e nel riepilogo da `checkScope()`.
	 * `validation.js::validateScope()` non richiede **alcuna** modifica per
	 * intercettare questo stato: itera già ogni `input`/`select`/`textarea`
	 * nello scope e chiama `checkValidity()`, che considera automaticamente
	 * un `customValidity` non vuoto come non valido — stesso principio del
	 * `pattern` HTML nativo su Data/Email.
	 *
	 * Deve essere richiamata ad ogni ricalcolo (non solo alla navigazione):
	 * un messaggio impostato in un giro precedente va sempre **azzerato**
	 * esplicitamente se la condizione non è più vera (`setCustomValidity`
	 * è sticky, non si annulla da sola).
	 *
	 * @param {HTMLFormElement} form       Elemento form.
	 * @param {Object}          totalField Campo Totale (con `source_fields`).
	 * @param {Object}          fieldsById Tutti i campi di primo livello, indicizzati per id.
	 * @param {Object}          values     Valori correnti, indicizzati per id di campo.
	 * @return {void}
	 */
	function updateTierOverflowValidity( form, totalField, fieldsById, values ) {
		var sourceFields = Array.isArray( totalField.source_fields ) ? totalField.source_fields : [];

		sourceFields.forEach( function ( source ) {
			if ( ! source || 'object' !== typeof source ) {
				return;
			}

			// QP-002: un Quantità con prezzo proprio a scaglioni con overflow
			// bloccante è essa stessa la sorgente: il blocco va sul proprio input.
			var ownSource = fieldsById[ String( source.field_id || '' ) ];

			if ( ownSource && 'quantity' === ownSource.type && ownSource.pricing ) {
				var ownInput = form.querySelector( '[name="field_' + String( ownSource.id ).toLowerCase() + '"]' );

				if ( ownInput ) {
					var ownMessage = '';
					var ownQty     = LFF.Calculations.resolveQuantityValue( ownSource, values[ ownSource.id ] );

					// Quantità 0 = "non lo voglio": bloccata solo se il campo è obbligatorio.
					if ( 'tiered' === ownSource.pricing.mode && 'block' === ownSource.pricing.tier_overflow && null !== ownQty &&
						( 0 !== ownQty || ownSource.required ) &&
						LFF.Conditions.isFieldVisible( ownSource, fieldsById, values ) &&
						null === LFF.Calculations.resolveOwnPrice( ownSource.pricing, ownQty ) ) {
						ownMessage = ( LFF.ErrorTexts && LFF.ErrorTexts.text( ownInput, 'tier_overflow' ) ) ||
							( i18n.tierOverflowBlocked || 'The quantity entered does not fall within any price tier configured for "{option}" (field "{field}").' )
								.replace( '{option}', ownSource.label || '' )
								.replace( '{field}', ownSource.label || '' );
					}

					ownInput.setCustomValidity( ownMessage );
				}

				return;
			}

			var quantityId = String( source.quantity_field_id || '' );

			if ( '' === quantityId ) {
				return;
			}

			var quantityInput = form.querySelector( '[name="field_' + quantityId.toLowerCase() + '"]' );

			if ( ! quantityInput ) {
				return;
			}

			var quantityField = fieldsById[ quantityId ];
			var sourceField    = fieldsById[ String( source.field_id || '' ) ];
			var quantityValue  = LFF.Calculations.resolveQuantityValue( quantityField, values[ quantityId ] );
			var message        = '';

			if ( sourceField && null !== quantityValue ) {
				var rawSelected = values[ sourceField.id ];
				var selected    = Array.isArray( rawSelected )
					? rawSelected.map( function ( item ) { return String( item ); } )
					: [ String( null === rawSelected || undefined === rawSelected ? '' : rawSelected ) ];

				( Array.isArray( sourceField.options ) ? sourceField.options : [] ).forEach( function ( option ) {
					if ( '' !== message || 'tiered' !== option.pricing_mode || 'block' !== option.tier_overflow ) {
						return;
					}

					if ( -1 === selected.indexOf( String( option.label ) ) ) {
						return;
					}

					if ( null === LFF.Calculations.resolveTieredOption( option, quantityValue ) ) {
						message = ( LFF.ErrorTexts && LFF.ErrorTexts.text( quantityInput, 'tier_overflow' ) ) ||
							( i18n.tierOverflowBlocked || 'The quantity entered does not fall within any price tier configured for "{option}" (field "{field}").' )
								.replace( '{option}', option.label )
								.replace( '{field}', ( quantityField && quantityField.label ) || '' );
					}
				} );
			}

			quantityInput.setCustomValidity( message );
		} );
	}

	/**
	 * Scrive il testo di un `<output>` (Totale, Totale quantità, subtotale di
	 * riga) solo se cambia: un `<output>` è una regione live, e riscriverlo a
	 * ogni tasto con lo stesso valore lo faceva riannunciare dagli screen
	 * reader (PF-009, docs/ARCHITECTURE.md §33.4).
	 *
	 * @param {HTMLElement} output Elemento `<output>`.
	 * @param {string}      text   Testo già formattato.
	 * @return {void}
	 */
	function setOutputText( output, text ) {
		if ( output.textContent !== text ) {
			output.textContent = text;
		}
	}

	/**
	 * LF-005: aggiorna dal vivo l'anteprima di ogni campo Totale presente nel
	 * formulario. Nessun effetto se `LFF.Calculations` non è caricato (script
	 * assente/JavaScript disattivato — il campo resta comunque leggibile e
	 * corretto alla submission, ricalcolato server-side, REQ-T-04) o se il
	 * formulario non ha campi `total` (`fieldConfigs` non porta mai
	 * `source_fields` in quel caso, vedi `FormRenderer::render_field_config()`).
	 *
	 * Vale anche per il campo "Totale quantità" (`total_quantity`) — stesso meccanismo,
	 * `data-logicoo-form-total-quantity` invece di `data-logicoo-form-total`
	 * (`Fields\TotalQuantityField::render()`) e `LFF.Calculations.computeQuantity()`
	 * invece di `.compute()`.
	 *
	 * @return {void}
	 */
	Controller.prototype.applyCalculations = function () {
		if ( ! window.LogicooFormFrontend.Calculations || ! window.LogicooFormFrontend.Validation ) {
			return;
		}

		var values     = LFF.Validation.collectValues( this.form, this.fieldConfigs );
		var fieldsById = this.fieldsById;
		var root       = this.root;
		var form       = this.form;

		this.fieldConfigs.forEach( function ( field ) {
			var isTotal         = 'total' === field.type;
			var isTotalQuantity = 'total_quantity' === field.type;

			// RP-014 — subtotale di ogni riga del gruppo, con il formato del primo Totale del form.
			if ( 'repeater' === field.type && field.subtotal && LFF.Calculations.computeRowSubtotal ) {
				Array.prototype.forEach.call( root.querySelectorAll( '[data-lf-repeater="' + field.id + '"] [data-lf-row]' ), function ( rowEl ) {
					var output = rowEl.querySelector( '[data-lf-row-subtotal]' );

					if ( ! output || rowEl.closest( 'template' ) ) {
						return;
					}

					setOutputText( output, LFF.Calculations.format(
						LFF.Calculations.computeRowSubtotal( field, fieldsById, values, rowEl.getAttribute( 'data-lf-row' ) ),
						field.subtotal_format || {}
					) );
					output.parentNode.hidden = false;
				} );

				return;
			}

			if ( ! isTotal && ! isTotalQuantity ) {
				return;
			}

			if ( isTotal ) {
				updateTierOverflowValidity( form, field, fieldsById, values );
			}

			var total  = isTotal
				? LFF.Calculations.compute( field, fieldsById, values )
				: LFF.Calculations.computeQuantity( field, fieldsById, values );
			var attr   = isTotal ? 'data-logicoo-form-total' : 'data-logicoo-form-total-quantity';
			var output = root.querySelector( '[' + attr + '="' + field.id + '"]' );

			if ( output ) {
				setOutputText( output, LFF.Calculations.format( total, field ) );
			}
		} );
	};

	/**
	 * @param {Event} event Evento di submit nativo.
	 * @return {void}
	 */
	Controller.prototype.onSubmit = function ( event ) {
		event.preventDefault();

		// M-18 — un form già inviato, o con un invio in corso, non parte una seconda volta (tasto Invio compreso).
		if ( this.sent || this.sending ) {
			return;
		}

		/*
		 * Scrive il data URL PNG di ogni campo firma nel proprio hidden input
		 * prima di qualunque validazione/serializzazione — sia su un click
		 * "Avanti" (pagina intermedia) sia sull'invio finale, dato che il
		 * campo firma può vivere su una pagina qualunque del wizard
		 * (docs/ARCHITECTURE.md §17.2.1).
		 */
		if ( window.LogicooFormFrontend.SignatureField ) {
			LFF.SignatureField.sync( this.root );
		}

		var isLastPage = -1 === this.siblingVisiblePage( 1 );

		/*
		 * Il pulsante "Invia" resta l'unico <button type="submit"> nel DOM
		 * anche quando nascosto sulle pagine non finali (markup di base senza
		 * JS: un solo pulsante di invio, vedi Frontend\FormRenderer) — un
		 * pulsante hidden resta comunque il "pulsante di default" del form per
		 * l'invio implicito da tastiera (tasto Invio in un campo di testo), che
		 * altrimenti invierebbe l'intero form saltando le pagine successive
		 * (i loro campi, dentro una <section hidden>, sono esclusi dalla
		 * constraint validation nativa e non bloccherebbero l'invio). Su una
		 * pagina non finale l'invio implicito va quindi trattato come "Avanti".
		 */
		if ( this.pages.length > 1 && ! isLastPage ) {
			this.advance();

			return;
		}

		if ( window.LogicooFormFrontend.Validation && ! this.checkScope( this.form ) ) {
			return;
		}

		var controller = this;

		if ( ! window.LogicooFormFrontend.Recaptcha ) {
			this.submit();
			return;
		}

		LFF.Recaptcha.refreshToken( this.root )
			.then( function () {
				controller.submit();
			} )
			.catch( function () {
				controller.onError( [ i18n.recaptchaError || 'Anti-spam verification failed. Reload the page and try again.' ] );
			} );
	};

	/**
	 * Chiede al server nonce nuovi per questo formulario e li scrive nei campi
	 * hidden (quelli stampati nell'HTML scadono su una pagina in cache o rimasta
	 * aperta a lungo). Risolve `true` se i campi sono stati aggiornati.
	 *
	 * @return {Promise<boolean>}
	 */
	Controller.prototype.refreshNonces = function () {
		var form = this.form;
		var idField = form.querySelector( 'input[name="logicoo_form_form_id"]' );

		if ( ! idField || ! data || ! data.ajaxUrl || ! data.refreshNonceAction || 'undefined' === typeof window.FormData || 'undefined' === typeof window.fetch ) {
			return Promise.resolve( false );
		}

		var body = new FormData();
		body.set( 'action', data.refreshNonceAction );
		body.set( 'logicoo_form_form_id', idField.value );

		// ML-003 — lingua della pagina (campo presente solo con un plugin multilingue).
		var localeField = form.querySelector( 'input[name="logicoo_form_locale"]' );

		if ( localeField ) {
			body.set( 'logicoo_form_locale', localeField.value );
		}

		return fetch( data.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success || ! json.data || ! json.data.nonces ) {
					return false;
				}

				Object.keys( json.data.nonces ).forEach( function ( name ) {
					var input = form.querySelector( 'input[name="' + name + '"]' );

					if ( input ) {
						input.value = json.data.nonces[ name ];
					}
				} );

				return true;
			} )
			.catch( function () {
				return false;
			} );
	};

	/**
	 * @param {boolean} [retried] `true` se è già il secondo tentativo dopo un rinnovo dei nonce (mai più di uno).
	 * @return {void}
	 */
	Controller.prototype.submit = function ( retried ) {
		var controller = this;

		if ( ! data || ! data.ajaxUrl || 'undefined' === typeof window.FormData || 'undefined' === typeof window.fetch ) {
			this.form.submit();

			return;
		}

		var formData = new FormData( this.form );
		formData.set( 'action', data.action );

		this.setSending( true );
		this.hideAjaxNotice();

		fetchWithTimeout( data.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				controller.setSending( false );

				// AE-001 — il server ha risposto: gli errori dell'invio precedente (resi dal server o dall'esito AJAX)
				// non valgono più. Nel `.catch()` restano, nessun nuovo controllo li ha smentiti (AE-003).
				if ( json ) {
					controller.clearFieldErrors();
				}

				if ( json && json.success ) {
					// QC-016: prima del redirect o del messaggio.
					controller.emit( 'submitted', { success: true, reference: String( ( json.data && json.data.reference ) || '' ) } );
					controller.onSuccess( ( json.data ) || {} );
				} else if ( ! retried && json && json.data && 'invalid_nonce' === json.data.code ) {
					controller.refreshNonces().then( function ( refreshed ) {
						if ( refreshed ) {
							controller.submit( true );
						} else {
							controller.emit( 'submitted', { success: false, code: 'invalid_nonce' } );
							controller.onError( json.data.errors || [] );
						}
					} );
				} else {
					controller.emit( 'submitted', { success: false, code: String( ( json && json.data && json.data.code ) || '' ) } );
					controller.onError( ( json && json.data && json.data.errors ) || [], ( json && json.data && json.data.field_errors ) || {} );
				}
			} )
			.catch( function ( error ) {
				// Risposta non arrivata o non leggibile (timeout, rete, errore del server): i dati restano nel form e
				// un nuovo tentativo è sicuro, porta la stessa chiave di idempotenza.
				controller.setSending( false );
				controller.emit( 'submitted', { success: false, code: error && error.timedOut ? 'timeout' : 'network' } );
				controller.onError( error && error.timedOut ? [ i18n.timeoutError || 'The server is taking too long to respond. Your answers are still in the form: you can submit again safely.' ] : [] );
			} );
	};

	/**
	 * @param {boolean} sending Se un invio AJAX è in corso.
	 * @return {void}
	 */
	Controller.prototype.setSending = function ( sending ) {
		this.sending = sending;

		if ( ! this.submitButton ) {
			return;
		}

		this.submitButton.disabled = sending;

		if ( sending ) {
			this.submitButton.setAttribute( 'data-logicoo-form-sending', '1' );
			this.submitButton.textContent = i18n.sending || 'Submitting…';
		} else {
			this.submitButton.removeAttribute( 'data-logicoo-form-sending' );
			this.submitButton.textContent = this.submitDefaultLabel;
		}
	};

	/**
	 * @param {Object} result `{reference, redirectUrl?, message?, calendarUrl?}` restituito da `Submission\AjaxSubmissionHandler`.
	 * @return {void}
	 */
	Controller.prototype.onSuccess = function ( result ) {
		if ( result.redirectUrl ) {
			window.location.href = result.redirectUrl;
			return;
		}

		this.root.classList.add( 'logicoo-form--sent' );
		this.lockSentForm();

		if ( this.idempotencyInput ) {
			this.idempotencyInput.value = newIdempotencyKey();
		}

		var container = document.createElement( 'div' );
		if ( result.message ) {
			// Contenuto amministratore, già filtrato server-side con
			// `wp_kses_post()` al salvataggio — mai testo del
			// visitatore che compila il form: sicuro da inserire come HTML,
			// stesso principio già applicato a `Fields\HtmlField::render()`.
			container.innerHTML = result.message; // eslint-disable-line no-unsanitized/property
		} else {
			container.textContent = i18n.successDefault || 'Thank you, your message has been sent successfully.';
		}

		if ( result.reference ) {
			var reference = document.createElement( 'p' );
			reference.className = 'logicoo-form-notice-reference';
			reference.textContent = ( i18n.referenceLabel || 'Reference number:' ) + ' ' + result.reference;
			container.appendChild( reference );
		}

		// BK-043 — link firmato "Add to calendar" (stesso indirizzo dello stesso sito, mai inserito come HTML).
		if ( result.calendarUrl && /^https?:\/\//.test( String( result.calendarUrl ) ) ) {
			var calendar = document.createElement( 'p' );
			var link = document.createElement( 'a' );
			calendar.className = 'logicoo-form-notice-calendar';
			link.href = String( result.calendarUrl );
			link.setAttribute( 'download', '' );
			link.textContent = i18n.calendarLabel || 'Add to calendar';
			calendar.appendChild( link );
			container.appendChild( calendar );
		}

		this.showAjaxNotice( container, 'success' );

		// Il pulsante che aveva il fuoco ora è disattivato: il fuoco passa all'esito, che resta fuori dal form.
		// M3c — il messaggio dell'amministratore arriva dal server nella lingua del sito: con la pagina tradotta nel
		// browser il fuoco (e quindi la lettura) aspetta la traduzione. Il messaggio non sta mai nella pagina prima
		// dell'invio: può contenere ciò che spetta solo a chi ha inviato (link, codici).
		var self = this;

		if ( result.message && LFF.whenTranslated ) {
			LFF.whenTranslated( container, function () {
				self.focusAjaxNotice( true );
			} );
		} else {
			this.focusAjaxNotice( true );
		}

		this.completeProgress();
	};

	/**
	 * M-18 — dopo l'invio il form resta visibile ma non è più operabile, né col mouse né da tastiera né per le
	 * tecnologie assistive: `inert` sul form (lo stesso attributo che il server scrive dopo un invio senza
	 * JavaScript) e, per i browser che non lo conoscono, ogni controllo disattivato.
	 *
	 * @return {void}
	 */
	Controller.prototype.lockSentForm = function () {
		this.sent = true;
		this.form.setAttribute( 'inert', '' );

		Array.prototype.forEach.call( this.form.querySelectorAll( 'input, select, textarea, button' ), function ( control ) {
			control.disabled = true;
		} );

		Array.prototype.forEach.call( this.form.querySelectorAll( 'canvas[tabindex]' ), function ( canvas ) {
			canvas.setAttribute( 'tabindex', '-1' );
		} );
	};

	/**
	 * @param {string[]} errors        Messaggi di errore restituiti dal server, tutti (elenco nel riquadro).
	 * @param {Object}   [fieldErrors] Gli stessi messaggi per id di campo (`field_errors` della risposta), se noti.
	 * @return {void}
	 */
	Controller.prototype.onError = function ( errors, fieldErrors ) {
		var marked = fieldErrors ? this.showFieldErrors( fieldErrors ) : [];
		var target = this.errorPageIndex( marked );

		// AE-007 — pagina del primo campo con un errore, senza portarvi il fuoco (AE-005, sotto).
		if ( -1 !== target ) {
			var before = this.currentPageIndex;

			this.keepFocusOnPageChange = true;
			this.goToNearestVisible( target );

			if ( before === this.currentPageIndex ) {
				this.keepFocusOnPageChange = false;
			}
		}

		// AE-005 — durante l'invio il pulsante è disattivato e il fuoco si perde: come dopo il successo, va all'esito,
		// che gli screen reader leggono per intero (un `role="alert"` mostrato senza fuoco veniva letto solo "avviso").
		if ( errors.length ) {
			// VE-004 — stesso riepilogo del browser e del server: ogni voce che corrisponde a un campo segnato è un link.
			this.showErrorSummary( this.ajaxErrorEntries( errors, fieldErrors || {}, marked ) );

			return;
		}

		var container = document.createElement( 'div' );

		container.textContent = i18n.networkError || i18n.errorDefault || 'An error occurred. Please check your details and try again.';
		this.showAjaxNotice( container, 'error' );
		this.focusAjaxNotice( false );
	};

	/**
	 * VE-002…VE-005 — controllo di una pagina (o del form) prima di andare avanti o di inviare: con errori, tolti
	 * quelli precedenti, ogni campo non valido mostra il suo messaggio sotto il controllo (stesso markup del server,
	 * `showFieldErrors()`), il riepilogo compare in cima e riceve il fuoco; il form non cambia pagina. Un controllo
	 * riuscito è il "tentativo successivo" di VE-006: il riepilogo degli errori di prima sparisce (altrimenti "Avanti"
	 * lo porterebbe sulla pagina dopo); un avviso di successo resta.
	 *
	 * @param {HTMLElement} scopeEl Pagina corrente o form.
	 * @return {boolean} `true` se tutto è valido.
	 */
	Controller.prototype.checkScope = function ( scopeEl ) {
		var result = LFF.Validation.validateScope( scopeEl );

		if ( result.valid ) {
			if ( this.ajaxNoticeEl && ! this.ajaxNoticeEl.hidden && this.ajaxNoticeEl.classList.contains( 'logicoo-form-ajax-notice--error' ) ) {
				this.hideAjaxNotice();
			}

			return true;
		}

		this.clearFieldErrors();
		this.showFieldErrors( result.fieldErrors );

		var form = this.form;

		this.showErrorSummary(
			result.items.map( function ( item ) {
				var col = '' !== item.key ? form.querySelector( '[data-logicoo-form-field="' + item.key + '"]' ) : null;
				var row = col ? col.closest( '[data-lf-row]' ) : null;
				var title = row ? row.querySelector( '[data-lf-row-title]' ) : null;

				return {
					text: item.messages.join( ' ' ),
					target: messageIdIn( col ),
					row: title ? String( title.textContent || '' ).trim() : ''
				};
			} )
		);

		return false;
	};

	/**
	 * Voci del riepilogo per un errore AJAX: il testo del server e, se corrisponde a un messaggio sotto un campo
	 * segnato (uguale, o in coda per un campo di una riga, "titolo: messaggio"), l'id di quel messaggio.
	 *
	 * @param {string[]}      errors      Messaggi del server.
	 * @param {Object}        fieldErrors `field_errors` della risposta.
	 * @param {HTMLElement[]} marked      Colonne segnate da `showFieldErrors()`.
	 * @return {Array<{text: string, target: string, row: string}>}
	 */
	Controller.prototype.ajaxErrorEntries = function ( errors, fieldErrors, marked ) {
		var anchors = [];

		marked.forEach( function ( col ) {
			var key = col.getAttribute( 'data-logicoo-form-field' );
			var id  = messageIdIn( col );

			if ( id && Object.prototype.hasOwnProperty.call( fieldErrors, key ) ) {
				[].concat( fieldErrors[ key ] ).forEach( function ( message ) {
					anchors.push( { id: id, message: String( message ) } );
				} );
			}
		} );

		return errors.map( function ( error ) {
			var text   = String( error );
			var target = '';

			for ( var i = 0; i < anchors.length; i++ ) {
				var message = anchors[ i ].message;

				if ( '' !== message && ( text === message || text.slice( -message.length ) === message ) ) {
					target = anchors[ i ].id;
					anchors.splice( i, 1 );
					break;
				}
			}

			return { text: text, target: target, row: '' };
		} );
	};

	/**
	 * VE-004 — riepilogo degli errori nel riquadro dell'esito: introduzione e un elemento per voce, link al messaggio
	 * sotto il campo se noto; il titolo della riga, per un campo di un gruppo, è un testo a sé prima del messaggio
	 * (due testi tradotti ciascuno per intero). Testi dal catalogo del form, costruiti via DOM (mai HTML grezzo).
	 *
	 * @param {Array<{text: string, target: string, row: string}>} entries Voci.
	 * @return {void}
	 */
	Controller.prototype.showErrorSummary = function ( entries ) {
		var container = document.createElement( 'div' );
		var intro     = document.createElement( 'p' );
		var list      = document.createElement( 'ul' );

		intro.textContent = this.formText( 'intro' ) || i18n.errorDefault || 'An error occurred. Please check your details and try again.';
		list.className    = 'logicoo-form-notice-errors';

		entries.forEach( function ( entry ) {
			var item   = document.createElement( 'li' );
			var holder = item;

			if ( entry.target ) {
				holder = document.createElement( 'a' );
				holder.href = '#' + entry.target;
				item.appendChild( holder );
			}

			if ( entry.row ) {
				var row = document.createElement( 'span' );

				row.className   = 'logicoo-form-notice-row';
				row.textContent = entry.row;
				holder.appendChild( row );
				holder.appendChild( document.createTextNode( ' ' ) );
			}

			holder.appendChild( document.createTextNode( entry.text ) );
			list.appendChild( item );
		} );

		container.appendChild( intro );
		container.appendChild( list );

		this.showAjaxNotice( container, 'error' );
		this.focusAjaxNotice( false );
	};

	/**
	 * Testo del catalogo del form (`Frontend\ErrorTexts::FORM_OWNER`), `''` se assente.
	 *
	 * @param {string} code Codice.
	 * @return {string}
	 */
	Controller.prototype.formText = function ( code ) {
		for ( var i = 0; i < this.root.children.length; i++ ) {
			var child = this.root.children[ i ];

			if ( '_form' === child.getAttribute( 'data-lf-error-texts' ) ) {
				var item = child.querySelector( '[data-lf-error="' + code + '"]' );

				return item ? String( item.textContent || '' ).replace( /\s+/g, ' ' ).trim() : '';
			}
		}

		return '';
	};

	/**
	 * VE-004 — clic su una voce del riepilogo: il fuoco va al controllo descritto da quel messaggio (al primo controllo
	 * di un gruppo di opzioni), mostrando prima la sua pagina se serve. Senza JavaScript il link porta al messaggio.
	 *
	 * @param {MouseEvent} event Clic nel contenitore del form.
	 * @return {void}
	 */
	Controller.prototype.onErrorLinkClick = function ( event ) {
		var link = event.target && event.target.closest ? event.target.closest( '.logicoo-form-notice-errors a[href^="#"]' ) : null;

		if ( ! link || ! this.root.contains( link ) ) {
			return;
		}

		var id      = decodeURIComponent( link.getAttribute( 'href' ).slice( 1 ) );
		var message = document.getElementById( id );

		if ( ! message || ! this.form.contains( message ) ) {
			return;
		}

		var target = null;

		Array.prototype.some.call( this.form.querySelectorAll( '[aria-describedby]' ), function ( el ) {
			if ( -1 !== el.getAttribute( 'aria-describedby' ).split( /\s+/ ).indexOf( id ) ) {
				target = el;
			}

			return null !== target;
		} );

		if ( target && 'group' === target.getAttribute( 'role' ) ) {
			target = target.querySelector( 'input:not([disabled]), select:not([disabled]), textarea:not([disabled])' ) || target;
		}

		if ( ! target ) {
			return;
		}

		event.preventDefault();

		var pageIndex = -1;

		this.pages.forEach( function ( page, index ) {
			if ( page.contains( target ) ) {
				pageIndex = index;
			}
		} );

		if ( -1 !== pageIndex && pageIndex !== this.currentPageIndex && this.pages.length > 1 ) {
			this.keepFocusOnPageChange = true;
			this.goToNearestVisible( pageIndex );
			this.keepFocusOnPageChange = false;
		}

		target.focus( { preventScroll: true } );
		target.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	};

	/**
	 * @param {boolean} preventScroll `true` quando la pagina è già stata portata all'esito.
	 * @return {void}
	 */
	Controller.prototype.focusAjaxNotice = function ( preventScroll ) {
		if ( ! this.ajaxNoticeEl ) {
			return;
		}

		this.ajaxNoticeEl.setAttribute( 'tabindex', '-1' );
		this.ajaxNoticeEl.focus( { preventScroll: preventScroll } );
	};

	/**
	 * AE-007 — pagina da mostrare dopo un errore AJAX: `-1` se il form ha una sola pagina, se nessun campo è segnato o se
	 * uno dei campi segnati è già nella pagina corrente; altrimenti l'indice della prima pagina con un campo segnato.
	 *
	 * @param {HTMLElement[]} marked Colonne dei campi segnati da `showFieldErrors()`.
	 * @return {number}
	 */
	Controller.prototype.errorPageIndex = function ( marked ) {
		if ( this.pages.length < 2 || ! marked.length ) {
			return -1;
		}

		var pages = this.pages;
		var holds = function ( index ) {
			return marked.some( function ( col ) {
				return pages[ index ].contains( col );
			} );
		};

		if ( holds( this.currentPageIndex ) ) {
			return -1;
		}

		for ( var i = 0; i < pages.length; i++ ) {
			if ( holds( i ) ) {
				return i;
			}
		}

		return -1;
	};

	/**
	 * AE-001 — toglie gli errori di un invio precedente: il riquadro del server (M-17) di questo form e, nei campi, i
	 * messaggi, `aria-invalid` e il solo id del messaggio da `aria-describedby` (M-18), resi dal server o da
	 * `showFieldErrors()` con lo stesso markup. Gli altri avvisi (successo, link di ripresa) restano.
	 *
	 * @return {void}
	 */
	Controller.prototype.clearFieldErrors = function () {
		var root = this.root;
		var form = this.form;

		Array.prototype.slice.call( root.children ).forEach( function ( child ) {
			if ( child.classList.contains( 'logicoo-form-notice--error' ) ) {
				root.removeChild( child );
			}
		} );

		this.clearErrorsIn( form );
	};

	/**
	 * Parte "campi" di `clearFieldErrors()`, anche per una sola colonna (VE-006, VE-007): messaggi del core, loro id in
	 * `aria-describedby`, `aria-invalid` e classe d'errore dentro un elemento.
	 *
	 * @param {HTMLElement} form Elemento in cui togliere gli errori (il form o una colonna).
	 * @return {void}
	 */
	Controller.prototype.clearErrorsIn = function ( form ) {
		var ids = [];

		// Solo i messaggi del core (id `logicoo-form-field-…-error`, server e `showFieldErrors()`): un addon può avere
		// un proprio messaggio con la stessa classe per la validazione dal vivo, e quello non si tocca.
		Array.prototype.forEach.call( form.querySelectorAll( '.logicoo-form-field-error' ), function ( message ) {
			if ( isCoreErrorId( message.id ) ) {
				ids.push( message.id );
				message.parentNode.removeChild( message );
			}
		} );

		if ( ids.length ) {
			Array.prototype.forEach.call( form.querySelectorAll( '[aria-describedby]' ), function ( el ) {
				var tokens = el.getAttribute( 'aria-describedby' ).split( /\s+/ ).filter( Boolean );
				var kept   = tokens.filter( function ( token ) {
					return -1 === ids.indexOf( token );
				} );

				if ( kept.length === tokens.length ) {
					return;
				}

				el.removeAttribute( 'aria-invalid' );

				if ( kept.length ) {
					el.setAttribute( 'aria-describedby', kept.join( ' ' ) );
				} else {
					el.removeAttribute( 'aria-describedby' );
				}
			} );
		}

		Array.prototype.forEach.call( form.querySelectorAll( '.logicoo-form-field--invalid' ), function ( wrapper ) {
			wrapper.classList.remove( 'logicoo-form-field--invalid' );

			if ( 'group' === wrapper.getAttribute( 'role' ) ) {
				wrapper.removeAttribute( 'aria-invalid' );
			}
		} );
	};

	/**
	 * AE-006 — errori per campo di una risposta AJAX, sotto i campi con lo stesso markup di
	 * `Fields\AbstractField::render_wrapper()` e `Fields\TextTwoColField::render()`. Un campo senza il contenitore
	 * `.logicoo-form-field` o senza controllo riconoscibile (markup proprio di un addon) si salta: il messaggio resta
	 * nel riquadro dell'esito.
	 *
	 * @param {Object} fieldErrors `{ idCampo: string[] }` (`C__r{k}` per una riga di un gruppo).
	 * @return {HTMLElement[]} Colonne `[data-logicoo-form-field]` segnate, nell'ordine del form.
	 */
	Controller.prototype.showFieldErrors = function ( fieldErrors ) {
		var marked = [];

		if ( ! fieldErrors || 'object' !== typeof fieldErrors ) {
			return marked;
		}

		Array.prototype.forEach.call( this.form.querySelectorAll( '[data-logicoo-form-field]' ), function ( col ) {
			var key      = col.getAttribute( 'data-logicoo-form-field' );
			var messages = Object.prototype.hasOwnProperty.call( fieldErrors, key ) ? [].concat( fieldErrors[ key ] ) : [];
			var text     = messages.map( String ).filter( function ( message ) {
				return '' !== message;
			} ).join( ' ' );
			var wrapper  = '' !== text ? col.querySelector( '.logicoo-form-field' ) : null;

			if ( ! wrapper ) {
				return;
			}

			var targets = [];
			var base    = '';
			var first   = null;

			if ( 'group' === wrapper.getAttribute( 'role' ) ) {
				targets = [ wrapper ];
				base    = String( wrapper.getAttribute( 'aria-labelledby' ) || '' ).replace( /-label$/, '' );
				// Come `render_wrapper()`: il messaggio descrive anche il primo controllo, perché NVDA non legge la
				// descrizione di un `role="group"` entrandoci.
				first   = base ? document.getElementById( base ) : null;
				first   = first && wrapper.contains( first ) ? first : null;
			} else {
				var controls = [];

				Array.prototype.forEach.call( wrapper.querySelectorAll( 'label.logicoo-form-field-label[for]' ), function ( label ) {
					var control = document.getElementById( label.getAttribute( 'for' ) );

					if ( control && wrapper.contains( control ) ) {
						controls.push( control );
					}
				} );

				// P-15 — nel campo a più sotto-campi il messaggio riguarda solo gli obbligatori rimasti vuoti. Se l'errore è
				// un altro (password troppo corta, conferma diversa: controlli pieni), i controlli non validi per il
				// browser, altrimenti il primo: il messaggio non resta mai solo nel riquadro.
				targets = controls;

				if ( controls.length > 1 ) {
					targets = controls.filter( function ( control ) {
						return control.required && '' === String( control.value ).trim();
					} );

					if ( ! targets.length ) {
						targets = controls.filter( function ( control ) {
							return control.validity && false === control.validity.valid;
						} );
					}

					if ( ! targets.length ) {
						targets = [ controls[ 0 ] ];
					}
				}
				base    = controls.length ? controls[ 0 ].id : '';
			}

			// Un id fuori dalla convenzione del core non si potrebbe togliere al prossimo esito: messaggio solo nel riquadro.
			if ( ! targets.length || ! isCoreErrorId( base + '-error' ) ) {
				return;
			}

			var message = document.createElement( 'p' );
			var last    = wrapper.lastElementChild;

			message.className   = 'logicoo-form-field-error';
			message.id          = base + '-error';
			message.textContent = text;

			// La descrizione "sotto il campo" del server (`{base}-description`) resta dopo il messaggio; altri paragrafi
			// dentro il controllo (l'aiuto di un campo di un addon) restano prima, come nel markup del server.
			if ( last && last.id === base + '-description' ) {
				wrapper.insertBefore( message, last );
			} else {
				wrapper.appendChild( message );
			}

			var describe = function ( el ) {
				var describedBy = String( el.getAttribute( 'aria-describedby' ) || '' ).trim();

				el.setAttribute( 'aria-describedby', ( describedBy ? describedBy + ' ' : '' ) + message.id );
			};

			targets.forEach( function ( target ) {
				target.setAttribute( 'aria-invalid', 'true' );
				describe( target );
			} );

			if ( first ) {
				describe( first );
			}

			wrapper.classList.add( 'logicoo-form-field--invalid' );
			marked.push( col );
		} );

		return marked;
	};

	/**
	 * @param {HTMLElement} contentEl Contenuto già costruito via DOM (mai HTML grezzo).
	 * @param {string}      type      `success`/`error`.
	 * @return {void}
	 */
	Controller.prototype.showAjaxNotice = function ( contentEl, type ) {
		if ( ! this.ajaxNoticeEl ) {
			return;
		}

		this.ajaxNoticeEl.textContent = '';
		this.ajaxNoticeEl.appendChild( contentEl );
		this.ajaxNoticeEl.className = 'logicoo-form-ajax-notice logicoo-form-ajax-notice--' + type;
		this.ajaxNoticeEl.hidden = false;
		this.ajaxNoticeEl.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
	};

	Controller.prototype.hideAjaxNotice = function () {
		if ( ! this.ajaxNoticeEl ) {
			return;
		}

		this.ajaxNoticeEl.hidden = true;
		this.ajaxNoticeEl.textContent = '';
	};

	/**
	 * AE-001/AE-006 — id di un messaggio d'errore sotto un campo scritto dal core: `{id del controllo}-error`, con l'id
	 * del controllo di `Fields\AbstractField::field_input_id()` (`logicoo-form-field-…`).
	 *
	 * @param {string} id Id dell'elemento.
	 * @return {boolean}
	 */
	function isCoreErrorId( id ) {
		return /^logicoo-form-field-.+-error$/.test( String( id || '' ) );
	}

	/**
	 * VE-006 — controllo in cui si scrive del testo (`textarea`, `input` che non sia scelta, file o simili): per questi
	 * ogni modifica produce `input`.
	 *
	 * @param {EventTarget|null} el Elemento.
	 * @return {boolean}
	 */
	function isTextEntry( el ) {
		if ( ! el || ! el.tagName ) {
			return false;
		}

		if ( 'TEXTAREA' === el.tagName ) {
			return true;
		}

		return 'INPUT' === el.tagName && -1 === [ 'checkbox', 'radio', 'file', 'range', 'color', 'hidden', 'submit', 'button', 'image', 'reset' ].indexOf( String( el.type || 'text' ).toLowerCase() );
	}

	/**
	 * Primo elemento che corrisponde al selettore e appartiene proprio a questa colonna (non a una colonna annidata,
	 * come i figli di un gruppo).
	 *
	 * @param {HTMLElement} col      Colonna `[data-logicoo-form-field]`.
	 * @param {string}      selector Selettore.
	 * @return {HTMLElement|null}
	 */
	function ownElement( col, selector ) {
		var found = col.querySelectorAll( selector );

		for ( var i = 0; i < found.length; i++ ) {
			if ( found[ i ].closest( '[data-logicoo-form-field]' ) === col ) {
				return found[ i ];
			}
		}

		return null;
	}

	/**
	 * @param {HTMLElement|null} col Colonna.
	 * @return {string} Id del messaggio del core sotto il campo, `''` se nessuno.
	 */
	function messageIdIn( col ) {
		var message = col ? ownElement( col, '.logicoo-form-field-error' ) : null;

		return message && isCoreErrorId( message.id ) ? message.id : '';
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `[data-logicoo-form]`.
	 * @return {Controller|null} Controller già avviato per questo contenitore.
	 */
	function controllerFor( rootEl ) {
		for ( var i = 0; i < controllers.length; i++ ) {
			if ( controllers[ i ].root === rootEl ) {
				return controllers[ i ];
			}
		}

		return null;
	}

	/**
	 * API pubblica (AP-011): avvia un form inserito nella pagina dopo il caricamento (popup, page builder). Un form
	 * già avviato non riparte.
	 *
	 * @param {HTMLElement} rootEl Contenitore `[data-logicoo-form]`.
	 * @return {boolean} `true` se il form è avviato (ora o prima).
	 */
	function init( rootEl ) {
		if ( ! rootEl || 'function' !== typeof rootEl.hasAttribute || ! rootEl.hasAttribute( 'data-logicoo-form' ) ) {
			return false;
		}

		if ( ! controllerFor( rootEl ) ) {
			new Controller( rootEl ); // eslint-disable-line no-new
		}

		return null !== controllerFor( rootEl );
	}

	/**
	 * API pubblica (AP-010): fotografia dei valori e della pagina di un form avviato.
	 *
	 * @param {HTMLElement} rootEl    Contenitore `[data-logicoo-form]`.
	 * @param {Object}      [options] `{ signature: true }` include le firme tracciate (AP-016, dato personale: chi lo
	 *                                conserva lo dichiara).
	 * @return {Object|null} `{ v, formId, page, values }`, `null` se il form non è avviato.
	 */
	function getState( rootEl, options ) {
		var controller = controllerFor( rootEl );

		return controller && LFF.FormState ? LFF.FormState.capture( controller, options ) : null;
	}

	/**
	 * API pubblica (AP-010): rimette i valori di una fotografia, ricalcola condizioni, calcoli e riepilogo, poi
	 * porta il form alla pagina salvata (se esiste ancora), senza consultare le guardie di pagina.
	 *
	 * @param {HTMLElement} rootEl Contenitore `[data-logicoo-form]`.
	 * @param {Object}      state  Fotografia di `getState()`.
	 * @return {Object|null} `{ restored, skipped }`, `null` se il form non è avviato o la fotografia non vale per lui.
	 */
	function restoreState( rootEl, state ) {
		var controller = controllerFor( rootEl );
		var result     = controller && LFF.FormState ? LFF.FormState.apply( controller, state ) : null;

		if ( ! result ) {
			return null;
		}

		controller.onFieldChange();

		var page = parseInt( state.page, 10 );

		// PC-007 — una pagina salvata che ora è nascosta porta alla visibile più vicina.
		controller.goToNearestVisible( page );

		return result;
	}

	LFF.init         = init;
	LFF.getState     = getState;
	LFF.restoreState = restoreState;

	function initAll() {
		document.querySelectorAll( '[data-logicoo-form]' ).forEach( init );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', initAll );
	} else {
		initAll();
	}
} )( window.LogicooFormFrontend, window.LogicooFormFrontendData );
