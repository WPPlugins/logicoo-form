/**
 * Formulario frontend — protegge i `<select>` nativi del plugin da un
 * enhancement automatico di terze parti.
 *
 * **Caso noto** (tema Salient): la funzione "Fancy Forms" del tema applica automaticamente
 * `jQuery.fn.select2` (libreria caricata da WooCommerce) a **ogni**
 * `<select>` della pagina tramite un selettore con una whitelist di
 * `:not()` di poche eccezioni note al tema — il nostro markup non ne fa
 * parte, quindi ogni `<select>` reso da questo plugin (prefisso telefonico
 * di `Fields\TelField`, il campo Selezione quando non è impostato come
 * "cercabile", i menu ora/minuti/AM-PM di `Fields\TimeField`, e il controllo
 * nativo interno del widget combobox di `select-search.js`) viene sostituito
 * visivamente e comportamentalmente dal proprio markup React-like di
 * `select2` — CSS del plugin per quel campo mai più applicabile, perché il
 * controllo realmente mostrato non è più il `<select>` che quel CSS
 * definisce.
 *
 * **Fix**: non una regola CSS (qui non basterebbe: `select2` nasconde il
 * `<select>` originale con la tecnica "clip" e inserisce un proprio markup
 * accanto, non solo una questione di cascata) ma la stessa API pubblica che
 * `select2` offre per questo esatto scenario — `.select2('destroy')`:
 * ripristina il `<select>` originale (nessun residuo di classe/attributo),
 * e il nostro CSS torna applicabile.
 *
 * **`MutationObserver` invece di un controllo una tantum all'init**: il
 * tema in questione carica un file dedicato proprio al differimento di
 * alcuni script (`nectar-delay-javascript.js`) — l'ordine reale fra
 * l'inizializzazione di `select2` da parte del tema e questo script non è
 * garantito né stabile fra siti diversi. Osservare la classe
 * `select2-hidden-accessible` (l'unico segnale che `select2` applica
 * sempre, sincrono con la propria inizializzazione) invece di un singolo
 * controllo a tempo fisso copre entrambi gli ordini, incluso un'eventuale
 * nuova inizializzazione dopo un cambio di stato osservato dal tema stesso.
 *
 * **Wrapper del tema**: `.select2('destroy')` non tocca il
 * `<div class="fancy-select-wrap">` che il tema inserisce prima di
 * applicare `select2`, con un `padding-top` pensato per il markup di
 * `select2` che disallinea il `<select>` nativo. Il wrapper si rimuove.
 * Se il tema trova un `<label>` subito prima o dopo il `<select>` (il caso
 * di questo plugin: `Fields\AbstractField::render_wrapper()` genera
 * `<label>...</label><select>...</select>` come fratelli diretti), lo
 * include nello stesso wrapper (`.wrapAll(...)`): per non perdere
 * l'etichetta (visibile e letta dal riepilogo RD-XXX) si reinserisce al
 * posto del wrapper ogni suo figlio, nello stesso ordine, non solo il
 * `<select>`.
 *
 * Nessuna dipendenza da `jQuery`/`select2`: se assenti (sito senza
 * WooCommerce, o senza il tema in questione), ogni chiamata è un no-op
 * innocuo — il `<select>` nativo del plugin non viene mai toccato.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	/**
	 * @param {HTMLSelectElement} select Controllo da liberare, se preso in carico da `select2`.
	 * @return {void}
	 */
	function release( select ) {
		if ( window.jQuery && window.jQuery.fn && window.jQuery.fn.select2 ) {
			var $select = window.jQuery( select );

			if ( $select.hasClass( 'select2-hidden-accessible' ) ) {
				$select.select2( 'destroy' );
			}
		}

		// Wrapper esterno lasciato indietro da `.select2('destroy')` — vedi
		// il commento in testa al file.
		var parent = select.parentElement;

		if ( parent && parent.classList.contains( 'fancy-select-wrap' ) ) {
			/*
			 * Reinserisce OGNI figlio rimasto nel wrapper al posto del
			 * wrapper stesso — non solo il `<select>`: il tema può aver
			 * avvolto anche il `<label>` adiacente
			 * (`e.prev('label').addBack().wrapAll(...)`), che altrimenti
			 * andrebbe perso.
			 */
			while ( parent.firstChild ) {
				parent.parentNode.insertBefore( parent.firstChild, parent );
			}

			parent.remove();
		}
	}

	/**
	 * @param {HTMLSelectElement} select Controllo da proteggere.
	 * @return {void}
	 */
	function guard( select ) {
		if ( select.dataset.lfGuarded ) {
			return;
		}

		select.dataset.lfGuarded = '1';
		release( select );

		new MutationObserver( function () {
			release( select );
		} ).observe( select, { attributes: true, attributeFilter: [ 'class' ] } );
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function init( rootEl ) {
		rootEl.querySelectorAll( 'select' ).forEach( guard );
	}

	LFF.NativeSelectGuard = {
		init: init,
		initIn: init
	};
} )( window.LogicooFormFrontend );
