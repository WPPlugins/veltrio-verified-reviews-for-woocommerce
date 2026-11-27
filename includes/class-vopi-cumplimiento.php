<?php
/**
 * Comprueba si las opiniones de la tienda cumplen el artículo 20.4 del TRLGDCU.
 *
 * ⚠️ LA REGLA QUE HACE QUE ESTO SE PUEDA DECIR SIN MENTIR
 *
 * Aquí NO se certifica nada. Se COMPRUEBA y se informa del resultado, con las cifras al
 * lado. Si las tres comprobaciones salen bien, se puede afirmar que se cumple **y enseñar
 * por qué**. Si alguna falla, se dice exactamente cuál y cuántas opiniones la incumplen.
 *
 * La diferencia con un sello es toda: un sello es una promesa que alguien tiene que creerse;
 * esto es una cuenta que cualquiera puede repetir.
 *
 * LO QUE DICE LA LEY, verificado en el texto consolidado del BOE (13-ago-2026):
 *
 *   Art. 20.4 TRLGDCU — «el empresario deberá facilitar información clara a los consumidores
 *   y usuarios sobre la manera en que se procesan las reseñas» y sobre «el hecho de que el
 *   empresario garantice o no que dichas reseñas publicadas han sido efectuadas por
 *   consumidores y usuarios que han utilizado o adquirido realmente el bien o servicio».
 *
 *   Y: «las reseñas emitidas deberán referirse a productos o servicios adquiridos o
 *   utilizados en los treinta días naturales anteriores a la fecha de la reseña».
 *
 * 🔑 LA OBLIGACIÓN ES INFORMAR. No es una promesa difusa: es un requisito concreto, y por eso
 * se puede comprobar. Lo que NO se comprueba aquí —ni se afirma— es nada que dependa de lo
 * que la tienda haga fuera de este plugin.
 *
 * POR QUÉ NINGÚN COMPETIDOR PUEDE HACER ESTO: para saber si una reseña viene de una compra
 * real hace falta tenerla atada a un pedido concreto. Aquí cada opinión guarda de qué pedido
 * salió y cuándo (`VOPI_Prueba`). Sin ese dato, lo único que se puede hacer es prometer.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/nucleo/Cumplimiento.php';

class VOPI_Cumplimiento {

	/** Ajuste donde se guarda si la página de información está publicada. */
	const OPCION_PAGINA = 'vopi_pagina_transparencia';

	/**
	 * Las tres comprobaciones, con sus cifras.
	 *
	 * @return array{cumple:bool,total:int,con_prueba:int,sin_prueba:int,ventana:int,
	 *               pagina:int,motivos:array}
	 */
	public static function revisar() {
		// 1. ¿CUÁNTAS OPINIONES NO VIENEN DE UNA COMPRA VERIFICADA?
		//
		// Son las que este plugin no recogió: metidas a mano, importadas o de otro plugin de
		// reseñas. De esas no se sabe de dónde salen, y son las que impiden afirmar nada.
		//
		// Se usa `get_comments()` y no SQL directo: respeta la caché de objetos y los filtros
		// de WordPress, y sobre todo **se puede probar**. Con una consulta a pelo, este
		// recuento —que es el que decide si el plugin afirma o no afirma— quedaba fuera del
		// alcance del banco de pruebas.
		$comunes = array(
			'type'   => 'review',
			'status' => 'approve',
			'count'  => true,
		);

		$total = (int) get_comments( $comunes );

		// 🔑 POR QUE LOS RECUENTOS CON META VAN POR IDs Y NO CON `count => true`.
		//
		// 16-ago-2026, en veltrio.es: esta pantalla decía «Opiniones de compra verificada
		// 3 / 2». Más verificadas que opiniones, que es imposible — y en la pantalla que
		// declara si se cumple una ley.
		//
		// `get_comments()` con `meta_key` hace un JOIN contra commentmeta, y con
		// `count => true` lo que devuelve son FILAS, no opiniones. Una reseña con la meta
		// repetida —pasaba: el plugin añadía `verified` que WooCommerce ya había puesto—
		// se contaba dos veces. Pidiendo los IDs y contando los ÚNICOS, el número es el de
		// opiniones aunque la base de datos venga sucia de versiones anteriores.
		$contar_unicas = static function ( $args ) use ( $comunes ) {
			$ids = get_comments(
				array_merge(
					$comunes,
					array( 'count' => false, 'fields' => 'ids' ),
					$args
				)
			);
			return count( array_unique( (array) $ids ) );
		};

		// LAS QUE TRAEN LA PRUEBA COMPLETA: las recogió este plugin, así que se sabe de qué
		// pedido salieron y en qué fechas. Son las que pueden enseñar la línea de debajo.
		$con_prueba = $contar_unicas(
			array(
				'meta_key'     => VOPI_Prueba::META_PEDIDO, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'EXISTS',
			)
		);

		// LAS QUE WOOCOMMERCE YA DA POR COMPRA VERIFICADA.
		//
		// 🔑 ESTA CUENTA FALTABA, y hacía que el semáforo diera falsos negativos. El artículo
		// 20.4 pide garantizar que la reseña viene de QUIEN COMPRÓ — y eso WooCommerce ya lo
		// sabe: marca `verified` cuando el correo de quien opina coincide con un pedido suyo.
		//
		// Pasó en veltrio.es: una opinión legítima, con `verified = 1`, escrita por el cliente
		// directamente en la ficha del producto porque el correo de solicitud nunca le llegó.
		// El plugin la contaba como «de origen desconocido» y avisaba de un incumplimiento que
		// no existía. Un aviso que da falsos negativos deja de creerse, y entonces no avisa de
		// nada.
		//
		// Lo que NO cambia: esas opiniones no enseñan la línea con las fechas debajo, porque
		// de ellas solo consta que hubo compra, no cuándo. Acreditadas sí; con prueba
		// completa, no.
		$verificadas = $contar_unicas(
			array(
				'meta_key'   => 'verified', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => '1',        // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		// Se cuenta como acreditada la que tenga cualquiera de las dos cosas. Se toma el mayor
		// de los dos recuentos y no la suma: una misma opinión puede tener las dos marcas, y
		// sumarlas daría más «verificadas» que opiniones hay.
		//
		// Y por encima, un tope que no depende de que las consultas de arriba sean correctas:
		// acreditadas NUNCA puede pasar del total. Es imposible por definición, así que si
		// vuelve a pasar —por otra causa que hoy no vemos— la pantalla se queda callada en
		// lugar de enseñar un «3 / 2» que nadie se puede creer.
		$acreditadas = self::acreditadas( $total, $con_prueba, $verificadas );
		$sin_prueba  = max( 0, $total - $acreditadas );  // el nucleo lo recalcula igual; se deja por claridad de lo de abajo

		// CUÁNTAS SE RECONCILIARON (se comprobaron contra un pedido ya existente) frente a las
		// recogidas por el enlace firmado. La página pública NO puede decir «recogida con un
		// enlace personal» sobre una que se escribió en la ficha y se verificó después: sería
		// una afirmación falsa en la página que declara el cumplimiento de la ley.
		$reconciliadas = $contar_unicas(
			array(
				'meta_key'   => VOPI_Prueba::META_ORIGEN, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => 'reconciliado',           // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		// Recogidas por enlace: las que tienen fechas de Opina y NO son reconciliadas.
		$con_enlace = max( 0, $con_prueba - $reconciliadas );

		// 2. EL PLAZO DE LOS 30 DÍAS.
		$ventana = class_exists( 'VOPI_Tokens' ) ? (int) VOPI_Tokens::dias_ventana_legal() : 0;

		// 3. ¿ESTÁ PUBLICADA LA INFORMACIÓN QUE EXIGE EL 20.4?
		$pagina = (int) get_option( self::OPCION_PAGINA, 0 );
		$viva   = ( $pagina > 0 && 'publish' === get_post_status( $pagina ) );

		// LA DECISION LA TOMA EL NUCLEO, que es PHP puro y no sabe de WordPress ni de idiomas:
		// devuelve los motivos como CODIGOS. Aqui solo se convierten en frases. Asi la ley se
		// escribe y se prueba una vez, y lo unico que cambia en PrestaShop es de donde salen
		// los numeros de arriba.
		$decision = \Veltrio\Opina\Nucleo\Cumplimiento::evaluar( $total, $con_prueba, $verificadas, $ventana, $viva );

		$motivos = array();
		foreach ( $decision['motivos'] as $m ) {
			switch ( $m['codigo'] ) {
				case \Veltrio\Opina\Nucleo\Cumplimiento::SIN_PRUEBA:
					$motivos[] = sprintf(
						/* translators: %d: número de opiniones. */
						_n(
							'Hay %d opinión publicada de la que no consta de qué compra viene.',
							'Hay %d opiniones publicadas de las que no consta de qué compra vienen.',
							$m['n'],
							'veltrio-verified-reviews-for-woocommerce'
						),
						$m['n']
					);
					break;
				case \Veltrio\Opina\Nucleo\Cumplimiento::VENTANA_EXCEDIDA:
					$motivos[] = __( 'El plazo para dejar una opinión está por encima de los 30 días naturales que marca el artículo 20.4.', 'veltrio-verified-reviews-for-woocommerce' );
					break;
				case \Veltrio\Opina\Nucleo\Cumplimiento::FALTA_PAGINA:
					$motivos[] = __( 'Falta publicar la página que explica cómo se procesan las opiniones.', 'veltrio-verified-reviews-for-woocommerce' );
					break;
			}
		}

		return array(
			// Se toma la del nucleo, NO `empty( $motivos )`: si algun dia el nucleo devuelve un
			// codigo que este switch no conoce, la lista saldria vacia y esto diria «cumple»
			// justo cuando NO cumple. La decision la tiene quien la toma.
			'cumple'      => $decision['cumple'],
			'total'       => $total,
			// Acreditadas: consta que quien opinó compró. Es lo que pide el 20.4.
			'con_prueba'  => $acreditadas,
			// De estas, además, se sabe de qué pedido y en qué fechas: son las que pueden
			// enseñar la línea de debajo de la reseña.
			'con_fechas'  => $con_prueba,
			// Cuántas se acreditaron contra un pedido ya existente (no por el enlace).
			'reconciliadas' => $reconciliadas,
			// Cuántas se recogieron por el enlace firmado. Solo si TODAS lo fueron puede la
			// página decir que se recogieron así.
			'con_enlace'  => $con_enlace,
			'sin_prueba'  => $sin_prueba,
			'ventana'     => $ventana,
			'pagina'      => $viva ? $pagina : 0,
			'motivos'     => $motivos,
		);
	}

	/**
	 * Cuántas opiniones cuentan como acreditadas, dados los tres recuentos.
	 *
	 * ESTA DECISIÓN VIVE EN UNA FUNCIÓN PURA A PROPÓSITO. Es la que produjo el «3 / 2» de
	 * veltrio.es, y metida dentro de `revisar()` no se podía probar sola: cualquier prueba
	 * tenía que montar comentarios, metas y consultas, y entonces medía otras cosas a la
	 * vez. Aquí se le pueden dar directamente los números imposibles y comprobar qué hace.
	 *
	 * - Se toma el MAYOR de los dos recuentos, no la suma: una misma opinión puede tener
	 *   las dos marcas y sumarlas daría más verificadas que opiniones.
	 * - Y nunca se pasa del total. Si vuelve a llegar un recuento imposible —por otra causa
	 *   que hoy no vemos— la pantalla dice una cifra creíble en vez de un «3 de 2» que
	 *   destruye la confianza en todo lo demás que enseña.
	 *
	 * @param int $total       Opiniones publicadas.
	 * @param int $con_prueba  Las que traen la prueba de Opina.
	 * @param int $verificadas Las que WooCommerce da por compra verificada.
	 * @return int
	 */
	public static function acreditadas( $total, $con_prueba, $verificadas ) {
		// La decision vive en el nucleo: aqui solo se llama, para que no haya dos copias.
		return \Veltrio\Opina\Nucleo\Cumplimiento::acreditadas( $total, $con_prueba, $verificadas );
	}

	/**
	 * Cuánto tarda de media un cliente en opinar, en días.
	 *
	 * Es el dato que más dice de si unas opiniones son reales: las fabricadas no tienen una
	 * distribución así. Devuelve null si no hay con qué calcularlo — **no se inventa un
	 * número para que la página quede bonita**.
	 *
	 * @return float|null
	 */
	public static function dias_medios() {
		$comentarios = get_comments(
			array(
				'type'         => 'review',
				'status'       => 'approve',
				'meta_key'     => VOPI_Prueba::META_COMPRA, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'EXISTS',
				// Tope: en una tienda con miles de opiniones no hace falta recorrerlas todas
				// para dar una media. Con las 500 últimas el número no cambia y la pantalla
				// no se cae.
				'number'       => 500,
			)
		);

		$dias = array();
		foreach ( (array) $comentarios as $c ) {
			$compra  = (int) get_comment_meta( $c->comment_ID, VOPI_Prueba::META_COMPRA, true );
			$opinion = (int) get_comment_meta( $c->comment_ID, VOPI_Prueba::META_OPINION, true );
			if ( $compra > 0 && $opinion > $compra ) {
				$dias[] = ( $opinion - $compra ) / DAY_IN_SECONDS;
			}
		}

		return empty( $dias ) ? null : round( array_sum( $dias ) / count( $dias ), 1 );
	}
}