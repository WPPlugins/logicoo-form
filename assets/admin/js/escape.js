/**
 * Escape dei valori inseriti nell'HTML costruito come stringa nelle schermate
 * admin (builder, notifiche, limiti) — A-03, docs/ARCHITECTURE.md §26.2.
 *
 * Un solo helper per tutto l'admin, senza DOM: converte sempre `& < > " '`
 * con una tabella fissa. Un escape basato su `textContent`/`innerHTML` non
 * converte le virgolette, e un valore dentro `value="…"` potrebbe chiudere
 * l'attributo e aggiungerne altri. `html()` e `attr()` fanno la stessa conversione:
 * restano due nomi perché il contesto sia leggibile dove si usano.
 *
 * API pubblica (anche per gli addon, stabile per la serie 1.x):
 * `window.LogicooFormEscape.html( value )`, `.attr( value )`.
 */
( function ( window ) {
	'use strict';

	var MAP = {
		'&': '&amp;',
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&#039;'
	};

	function convert( value ) {
		var text = null === value || undefined === value ? '' : String( value );

		return text.replace( /[&<>"']/g, function ( character ) {
			return MAP[ character ];
		} );
	}

	window.LogicooFormEscape = {
		html: convert,
		attr: convert
	};
} )( window );
