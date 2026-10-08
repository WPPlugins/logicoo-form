<?php
/**
 * Contenitore di servizi minimale.
 *
 * @package LogicooForm
 */

namespace LogicooForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contenitore di servizi ad-hoc (mappa id => factory, risoluzione lazy con
 * cache dell'istanza). Non è un framework di dependency injection completo:
 * è deliberatamente il minimo indispensabile per disaccoppiare le classi del
 * plugin senza introdurre una libreria esterna sproporzionata per la scala
 * del progetto (vedi docs/ARCHITECTURE.md §4.1).
 */
final class Container {

	/**
	 * Factory registrate, indicizzate per identificativo di servizio.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = array();

	/**
	 * Istanze già risolte, indicizzate per identificativo di servizio.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Registra (o sostituisce) la factory di un servizio.
	 *
	 * @param string   $id      Identificativo del servizio.
	 * @param callable $factory Funzione che, invocata con questo contenitore come unico argomento, produce il servizio.
	 * @return void
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Risolve un servizio, costruendolo al primo utilizzo e riutilizzando
	 * la stessa istanza nelle chiamate successive.
	 *
	 * @param string $id Identificativo del servizio.
	 * @return mixed
	 *
	 * @throws \InvalidArgumentException Se nessun servizio è registrato con questo identificativo.
	 */
	public function get( string $id ) {
		if ( ! array_key_exists( $id, $this->instances ) ) {
			if ( ! isset( $this->factories[ $id ] ) ) {
				throw new \InvalidArgumentException(
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio di eccezione interno (mai renderizzato come HTML), non output.
					sprintf( 'No service registered with identifier "%s".', $id )
				);
			}

			$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
		}

		return $this->instances[ $id ];
	}

	/**
	 * Indica se un servizio con questo identificativo è stato registrato.
	 *
	 * @param string $id Identificativo del servizio.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}
}
