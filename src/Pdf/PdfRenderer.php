<?php
/**
 * Wrapper sottile sulla libreria di rendering PDF (dompdf).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Pdf;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unico punto del progetto che invoca dompdf (`LogicooForm\Vendor\Dompdf\Dompdf`,
 * prefissata con Strauss: docs/ARCHITECTURE.md §26.1) — isolare la libreria
 * dietro questo confine netto rende più semplice un'eventuale sostituzione
 * futura senza toccare `Pdf\EntryPdfBuilder` (docs/ARCHITECTURE.md §17.3).
 *
 * **`isRemoteEnabled` esplicitamente `false`**: dompdf supporterebbe di
 * default il caricamento di immagini/CSS da URL remoti dentro l'HTML — mai
 * necessario qui (`EntryPdfBuilder` incorpora sempre le immagini come data
 * URI) e disattivato deliberatamente per due motivi, non uno solo: evita
 * qualunque rischio SSRF se in futuro l'HTML dovesse mai includere un valore
 * non completamente sotto controllo del plugin, ed è coerente con il
 * principio generale del progetto "nessuna chiamata di rete non dichiarata"
 * (unica chiamata remota esistente: reCAPTCHA, dichiarata in
 * `docs/SECURITY.md`).
 */
final class PdfRenderer {

	/**
	 * Genera i bytes PDF da un documento HTML già pronto.
	 *
	 * @param string $html Documento HTML completo (`Pdf\EntryPdfBuilder::build_html()`).
	 * @return string|null Bytes del PDF, o `null` se la libreria non è disponibile o la generazione fallisce (PD-009: mai un'eccezione propagata al chiamante).
	 */
	public static function render( string $html ): ?string {
		if ( ! class_exists( \LogicooForm\Vendor\Dompdf\Dompdf::class ) ) {
			return null;
		}

		try {
			$dompdf = new \LogicooForm\Vendor\Dompdf\Dompdf(
				array(
					'isRemoteEnabled' => false,
				)
			);

			$dompdf->setPaper( 'A4', 'portrait' );
			$dompdf->loadHtml( $html );
			$dompdf->render();

			return (string) $dompdf->output();
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
