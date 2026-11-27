<?php
/**
 * NUCLEO - la ventana de tiempo en la que la ley admite una opinion.
 *
 * PHP puro: recibe numeros y devuelve una decision. No sabe de pedidos, ni de WordPress, ni
 * de PrestaShop, y ni siquiera sabe que hora es -- se la tienen que dar. Eso ultimo es a
 * proposito: una decision que llama a `time()` por su cuenta no se puede probar de verdad,
 * solo se puede probar «hoy».
 *
 * DE DONDE SALE EL PLAZO. El articulo 20.4 del texto refundido de la Ley General para la
 * Defensa de los Consumidores y Usuarios pide que las opiniones se refieran a compras de
 * los TREINTA DIAS NATURALES anteriores.
 *
 * ⚠️ Y lo que NO es: esto no certifica nada. Comprueba una fecha contra un plazo. La
 * responsabilidad de cumplir la ley es del comerciante, no de un plugin.
 *
 * @package Veltrio\Opina\Nucleo
 */

namespace Veltrio\Opina\Nucleo; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Veltrio\Opina es el prefijo único de proveedor y producto, con más de cuatro letras.

class VentanaLegal {

	/** Los treinta dias naturales del articulo 20.4. */
	const DIAS_POR_DEFECTO = 30;

	/** Segundos que tiene un dia. Aqui no existe `DAY_IN_SECONDS`, que es de WordPress. */
	const DIA = 86400;

	/**
	 * ¿Esta compra sigue dentro de la ventana en la que la ley admite una reseña?
	 *
	 * 🔑 SE DEJA PASAR CUANDO FALTA EL DATO, y es una decision deliberada: si no se sabe
	 * cuando compro, el fallo es NUESTRO y no del cliente. Cerrarle la puerta a alguien que
	 * venia a ayudar, por un dato que nos falta a nosotros, es lo peor que se puede hacer.
	 *
	 * Con `$dias <= 0` la ventana esta desactivada y todo entra. Nunca por defecto.
	 *
	 * @param int $dias       Dias que dura la ventana. 0 o menos la desactiva.
	 * @param int $ts_compra  Momento de la compra, en segundos. 0 = no se sabe.
	 * @param int $ahora      Momento actual, en segundos.
	 * @return bool
	 */
	public static function dentro( $dias, $ts_compra, $ahora ) {
		$dias      = (int) $dias;
		$ts_compra = (int) $ts_compra;

		if ( $dias <= 0 ) {
			return true;
		}
		if ( $ts_compra <= 0 ) {
			return true;
		}

		return ( (int) $ahora - $ts_compra ) <= ( $dias * self::DIA );
	}

	/**
	 * Cuantos dias han pasado desde la compra. Para poder decirlo, no para decidir.
	 *
	 * @param int $ts_compra Momento de la compra, en segundos.
	 * @param int $ahora     Momento actual, en segundos.
	 * @return int Dias completos, o 0 si no se sabe cuando compro.
	 */
	public static function dias_transcurridos( $ts_compra, $ahora ) {
		$ts_compra = (int) $ts_compra;
		if ( $ts_compra <= 0 ) {
			return 0;
		}
		return (int) max( 0, floor( ( (int) $ahora - $ts_compra ) / self::DIA ) );
	}
}
