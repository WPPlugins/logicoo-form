/**
 * Schermata "Impostazioni" — enhancement JS che trasforma i pannelli
 * (sempre presenti e visibili nel markup di base) in schede tematiche.
 *
 * Progressive enhancement: senza JavaScript ogni sezione resta visibile,
 * impilata, con la propria intestazione — nessuna impostazione diventa
 * irraggiungibile. Con JavaScript attivo, solo un pannello alla volta è
 * visibile (`hidden`, che non esclude comunque i campi dalla submission del
 * form) e i link di navigazione assumono i ruoli ARIA di un vero tablist,
 * mai dichiarati staticamente nel markup perché senza JS non si comportano
 * da schede.
 */
window.LogicooFormSettings = window.LogicooFormSettings || {};

( function () {
	'use strict';

	function init() {
		var wrapper = document.querySelector( '.logicoo-form-settings-tabs' );

		if ( ! wrapper ) {
			return;
		}

		var nav    = wrapper.querySelector( '.nav-tab-wrapper' );
		var panels = wrapper.querySelector( '.logicoo-form-settings-panels' );
		var tabs   = Array.prototype.slice.call( nav.querySelectorAll( '.nav-tab' ) );

		if ( ! tabs.length ) {
			return;
		}

		nav.setAttribute( 'role', 'tablist' );
		panels.classList.add( 'logicoo-form-tabs-active' );

		/*
		 * Sopprime esplicitamente (via CSS, non solo ritardando `tabindex`)
		 * qualunque contorno di focus sui pannelli per l'intera durata del
		 * caricamento della pagina (rimossa solo in `finishInit()`, agganciata
		 * all'evento `load` — vedi sotto) — rete di sicurezza indipendente
		 * dalle tempistiche del browser: anche se il tentativo nativo di focus
		 * sul frammento URL dovesse comunque riuscire in questa finestra,
		 * resta invisibile.
		 */
		panels.classList.add( 'logicoo-form-settings-panels--initializing' );

		tabs.forEach( function ( tab, index ) {
			var panel = document.getElementById( tab.getAttribute( 'href' ).slice( 1 ) );

			if ( ! panel ) {
				return;
			}

			tab.setAttribute( 'role', 'tab' );
			tab.setAttribute( 'aria-controls', panel.id );
			panel.setAttribute( 'role', 'tabpanel' );

			tab.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				activate( tabs, tab );
			} );

			tab.addEventListener( 'keydown', function ( event ) {
				var targetIndex = null;

				if ( 'ArrowRight' === event.key || 'ArrowDown' === event.key ) {
					targetIndex = ( index + 1 ) % tabs.length;
				} else if ( 'ArrowLeft' === event.key || 'ArrowUp' === event.key ) {
					targetIndex = ( index - 1 + tabs.length ) % tabs.length;
				}

				if ( null === targetIndex ) {
					return;
				}

				event.preventDefault();
				tabs[ targetIndex ].focus();
				activate( tabs, tabs[ targetIndex ] );
			} );
		} );

		var initial = findTabByHash( tabs, window.location.hash ) || tabs[ 0 ];

		activate( tabs, initial );

		/*
		 * `tabindex="0"` sui pannelli, e la rimozione della classe che
		 * sopprime il contorno di focus, sono rimandati fino all'evento
		 * `load` della finestra (non un semplice `setTimeout(..., 0)`, che non
		 * basta). Motivo: se l'URL contiene
		 * già un hash che corrisponde a un pannello (es. al refresh, dato che
		 * activate() scrive l'hash nell'URL ad ogni cambio scheda), il
		 * browser tenta nativamente di portare lo scroll e il focus
		 * sull'elemento target come parte del caricamento della pagina — e,
		 * per specifica, **ritenta quell'operazione più volte finché il
		 * documento non risulta completamente caricato**, non una sola volta
		 * subito dopo il parsing. Un ritardo troppo breve (un solo tick)
		 * lascerebbe aperta la finestra in cui il browser ritenta. Rimandando sia `tabindex` sia la rimozione della
		 * classe di soppressione fino a `load`, i pannelli restano privi di
		 * bersaglio utile per l'intera finestra in cui il browser può ancora
		 * riprovare — il focus da tastiera resta comunque pienamente
		 * funzionante subito dopo, ben prima che un utente reale possa
		 * premere Tab.
		 */
		function finishInit() {
			tabs.forEach( function ( tab ) {
				var panel = document.getElementById( tab.getAttribute( 'href' ).slice( 1 ) );

				if ( panel ) {
					panel.setAttribute( 'tabindex', '0' );
				}
			} );

			if ( document.activeElement && wrapper.contains( document.activeElement ) && 'BODY' !== document.activeElement.tagName ) {
				document.activeElement.blur();
			}

			panels.classList.remove( 'logicoo-form-settings-panels--initializing' );
		}

		if ( 'complete' === document.readyState ) {
			window.setTimeout( finishInit, 0 );
		} else {
			window.addEventListener( 'load', finishInit );
		}
	}

	/**
	 * @param {Element[]} tabs       Tutti i link di navigazione.
	 * @param {string}    hash       Hash corrente dell'URL (con `#`).
	 * @return {Element|null}
	 */
	function findTabByHash( tabs, hash ) {
		if ( ! hash ) {
			return null;
		}

		return tabs.filter( function ( tab ) {
			return tab.getAttribute( 'href' ) === hash;
		} )[ 0 ] || null;
	}

	/**
	 * Attiva una scheda: mostra il suo pannello, nasconde gli altri,
	 * aggiorna gli attributi ARIA e l'hash dell'URL (senza forzare lo scroll
	 * nativo del browser, già neutralizzato da `preventDefault()` sul click).
	 *
	 * @param {Element[]} tabs   Tutti i link di navigazione.
	 * @param {Element}   active Scheda da attivare.
	 * @return {void}
	 */
	function activate( tabs, active ) {
		tabs.forEach( function ( tab ) {
			var isActive = tab === active;
			var panel    = document.getElementById( tab.getAttribute( 'href' ).slice( 1 ) );

			tab.classList.toggle( 'nav-tab-active', isActive );
			tab.setAttribute( 'aria-selected', isActive ? 'true' : 'false' );
			tab.setAttribute( 'tabindex', isActive ? '0' : '-1' );

			if ( panel ) {
				if ( isActive ) {
					panel.removeAttribute( 'hidden' );
				} else {
					panel.setAttribute( 'hidden', 'hidden' );
				}
			}
		} );

		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', active.getAttribute( 'href' ) );
		}
	}

	/**
	 * Scheda "reCAPTCHA": mostra solo le righe delle chiavi pertinenti alla
	 * versione selezionata (`data-recaptcha-group="v2|v3"`, emesso da
	 * `Admin\Pages\SettingsPage::recaptcha_group_attr()`) — nessuna riga
	 * mostrata quando la versione è "Nessuna". Progressive enhancement: senza
	 * JavaScript tutte le righe restano visibili, come qualunque altro
	 * pannello di questa pagina.
	 *
	 * @return void
	 */
	function initRecaptchaFields() {
		var select = document.getElementById( 'logicoo_form_recaptcha_version' );

		if ( ! select ) {
			return;
		}

		var rows = Array.prototype.slice.call( document.querySelectorAll( '[data-recaptcha-group]' ) );

		if ( ! rows.length ) {
			return;
		}

		function apply() {
			var version = select.value;

			rows.forEach( function ( row ) {
				row.hidden = row.getAttribute( 'data-recaptcha-group' ) !== version;
			} );
		}

		select.addEventListener( 'change', apply );
		apply();
	}

	/**
	 * `confirm()` nativo su richiesta di ripristino ai valori predefiniti
	 * (stesso pattern già in uso per le altre azioni distruttive del plugin —
	 * eliminazione risposte/notifiche/limiti, cancellazione campi nel
	 * builder). Progressive enhancement: senza JavaScript il pulsante invia
	 * comunque la richiesta al server, senza il passaggio di conferma —
	 * l'azione resta reversibile solo nel senso che richiede nonce+capability
	 * validi, non che ci sia un annullamento successivo.
	 *
	 * @return void
	 */
	function initResetConfirm() {
		var cfg = window.LogicooFormSettingsData;

		if ( ! cfg ) {
			return;
		}

		// Ripristino dello stile ed eliminazione dei file orfani (A-02).
		document.querySelectorAll( '[data-logicoo-form-confirm]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function ( event ) {
				var messageKey = button.getAttribute( 'data-logicoo-form-confirm' );

				if ( ! window.confirm( cfg[ messageKey ] ) ) { // eslint-disable-line no-alert
					event.preventDefault();
				}
			} );
		} );
	}

	/**
	 * Scheda "Stato e Supporto": pulsante "Copia System Report negli
	 * appunti" — puro miglioramento client-side, nessuna richiesta al
	 * server (il testo è già pronto nell'area di testo `readonly` renderizzata
	 * da PHP). Stessa tecnica Clipboard API + ripiego `execCommand('copy')`
	 * già in uso per "Copia identificativo campo" nel builder
	 * (`assets/admin/js/builder/fields.js`), qui adattata a un pulsante con
	 * testo visibile (non icona-soltanto): la conferma è lo scambio
	 * temporaneo del testo del pulsante stesso, che mantiene il focus dopo
	 * il click — nessuna regione `aria-live` separata necessaria.
	 *
	 * @return void
	 */
	function initSystemReportCopy() {
		var button   = document.getElementById( 'logicoo-form-copy-report' );
		var textarea = document.getElementById( 'logicoo-form-system-report' );
		var cfg      = window.LogicooFormSettingsData;

		if ( ! button || ! textarea || ! cfg ) {
			return;
		}

		var originalLabel = button.textContent;
		var resetTimer    = null;

		button.addEventListener( 'click', function () {
			copyReportToClipboard( textarea.value, function () {
				window.clearTimeout( resetTimer );
				button.textContent = cfg.copyReportSuccess;

				resetTimer = window.setTimeout( function () {
					button.textContent = originalLabel;
				}, 2000 );
			} );
		} );
	}

	/**
	 * @param {string}   value Testo da copiare.
	 * @param {Function} done  Richiamata dopo il tentativo di copia (riuscito o no).
	 * @return {void}
	 */
	function copyReportToClipboard( value, done ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( value ).then( done, function () {
				fallbackCopyReport( value, done );
			} );
		} else {
			fallbackCopyReport( value, done );
		}
	}

	/**
	 * Ripiego per browser privi di Clipboard API — mai la via primaria.
	 *
	 * @param {string}   value Testo da copiare.
	 * @param {Function} done  Richiamata a tentativo concluso.
	 * @return {void}
	 */
	function fallbackCopyReport( value, done ) {
		var temp = document.createElement( 'textarea' );
		temp.value = value;
		temp.setAttribute( 'readonly', '' );
		temp.style.position = 'absolute';
		temp.style.left = '-9999px';
		document.body.appendChild( temp );
		temp.select();

		try {
			document.execCommand( 'copy' );
		} catch ( error ) {
			// Nessuna azione: la copia semplicemente non riesce su browser molto datati.
		}

		document.body.removeChild( temp );
		done();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
		document.addEventListener( 'DOMContentLoaded', initRecaptchaFields );
		document.addEventListener( 'DOMContentLoaded', initResetConfirm );
		document.addEventListener( 'DOMContentLoaded', initSystemReportCopy );
	} else {
		init();
		initRecaptchaFields();
		initResetConfirm();
		initSystemReportCopy();
	}
} )();
