<?php
/**
 * NUCLEO - la decision del articulo 20.4, dados los numeros.
 *
 * PHP puro: no consulta nada, no traduce nada y no sabe en que tienda corre. Recibe los
 * recuentos ya hechos y devuelve si se cumple y por que no, con los motivos como CODIGOS.
 * Traducirlos es cosa del adaptador de cada plataforma.
 *
 * POR QUE ESTA SEPARADO, que es la razon de todo el nucleo:
 *
 * La parte cara de portar esto a PrestaShop no es la ley -- la ley es la misma-- sino
 * contar las opiniones, que en cada plataforma se hace distinto. Al separar la decision de
 * la cuenta, la ley se escribe una vez y se prueba una vez, y lo que cambia por plataforma
 * es solo de donde salen los cinco numeros.
 *
 * 🔑 LOS MOTIVOS SON CODIGOS, NO FRASES. Si aqui se devolvieran textos traducidos, el nucleo
 * tendria que saber de idiomas y de la plataforma que los traduce, y dejaria de ser nucleo.
 * El codigo viene con los datos que necesita la frase (`n`), para que el adaptador pueda
 * escribir «Hay 3 opiniones...» sin volver a calcular nada.
 *
 * @package Veltrio\Opina\Nucleo
 */

namespace Veltrio\Opina\Nucleo; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Veltrio\Opina es el prefijo único de proveedor y producto, con más de cuatro letras.

class Cumplimiento {

	/** Lo que exige el articulo 20.4: la opinion tiene que ser de una compra de los 30 dias naturales anteriores. */
	const DIAS_MAXIMOS = 30;

	/** Hay opiniones publicadas de las que no consta de que compra vienen. Trae `n`. */
	const SIN_PRUEBA = 'sin_prueba';

	/** El plazo para opinar pasa de los 30 dias que marca la ley, o no esta puesto. Trae `dias`. */
	const VENTANA_EXCEDIDA = 'ventana_excedida';

	/** Falta publicar la pagina que explica como se procesan las opiniones. */
	const FALTA_PAGINA = 'falta_pagina';

	/**
	 * Cuantas opiniones cuentan como acreditadas, dados los tres recuentos.
	 *
	 * ESTA DECISION VIVE EN UNA FUNCION PURA A PROPOSITO. Es la que produjo el «3 / 2» de
	 * veltrio.es, y metida dentro de la consulta no se podia probar sola: cualquier prueba
	 * tenia que montar comentarios, metas y consultas, y entonces media otras cosas a la vez.
	 *
	 * - Se toma el MAYOR de los dos recuentos, no la suma: una misma opinion puede tener las
	 *   dos marcas y sumarlas daria mas verificadas que opiniones.
	 * - Y nunca se pasa del total. Si vuelve a llegar un recuento imposible -por otra causa
	 *   que hoy no vemos- la pantalla dice una cifra creible en vez de un «3 de 2», que
	 *   destruye la confianza en todo lo demas que enseña.
	 *
	 * @param int $total       Opiniones publicadas.
	 * @param int $con_prueba  Las que traen la prueba de este plugin.
	 * @param int $verificadas Las que la tienda ya da por compra verificada.
	 * @return int
	 */
	public static function acreditadas( $total, $con_prueba, $verificadas ) {
		return max( 0, min( (int) $total, max( (int) $con_prueba, (int) $verificadas ) ) );
	}

	/**
	 * ¿Se puede afirmar que se cumple el 20.4, y si no, por que?
	 *
	 * ⚠️ Aqui NO se certifica nada: se comprueba y se informa del resultado con las cifras al
	 * lado. La diferencia con un sello es toda: un sello es una promesa que alguien tiene que
	 * creerse; esto es una cuenta que cualquiera puede repetir.
	 *
	 * @param int  $total       Opiniones publicadas.
	 * @param int  $con_prueba  Las que traen la prueba completa (pedido y fechas).
	 * @param int  $verificadas Las que la tienda da por compra verificada.
	 * @param int  $ventana     Dias que dura el enlace para opinar. 0 o menos = sin poner.
	 * @param bool $pagina_viva Si la pagina de transparencia esta publicada.
	 * @return array{cumple:bool,acreditadas:int,sin_prueba:int,motivos:array<int,array>}
	 */
	public static function evaluar( $total, $con_prueba, $verificadas, $ventana, $pagina_viva ) {
		$acreditadas = self::acreditadas( $total, $con_prueba, $verificadas );
		$sin_prueba  = max( 0, (int) $total - $acreditadas );
		$ventana     = (int) $ventana;

		$motivos = array();

		if ( $sin_prueba > 0 ) {
			$motivos[] = array( 'codigo' => self::SIN_PRUEBA, 'n' => $sin_prueba );
		}
		if ( $ventana <= 0 || $ventana > self::DIAS_MAXIMOS ) {
			$motivos[] = array( 'codigo' => self::VENTANA_EXCEDIDA, 'dias' => $ventana );
		}
		if ( ! $pagina_viva ) {
			$motivos[] = array( 'codigo' => self::FALTA_PAGINA );
		}

		return array(
			'cumple'      => empty( $motivos ),
			'acreditadas' => $acreditadas,
			'sin_prueba'  => $sin_prueba,
			'motivos'     => $motivos,
		);
	}
}
