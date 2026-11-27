<?php
/**
 * La puerta entre la versión base y la Pro.
 *
 * POR QUE EXISTE, Y POR QUE ANTES DE TENER NINGUNA FUNCION DE PAGO (13-ago-2026)
 *
 * Un plugin que nace gratis y al que se le añade la parte de pago meses después acaba con
 * los `if ( es_pro )` repartidos por todo el codigo, y cada funcion nueva obliga a tocar
 * cinco ficheros. Poner la puerta primero cuesta una tarde; ponerla despues, reescribir.
 *
 * COMO SE DECIDE SI HAY PRO. Hoy, por una opcion local que activa la licencia cuando el
 * servidor de licencias tenga dado de alta este producto. Mientras eso no exista:
 *
 *   - `es_pro()` devuelve false en todas las tiendas, y las funciones de pago no corren.
 *   - La interfaz NO miente: enseña lo que hace el Pro y dice claramente que no esta
 *     activo. No se anuncia como disponible algo que todavia no se puede comprar.
 *
 * 🔑 LA REGLA QUE NO SE SALTA: la version base sigue siendo un plugin COMPLETO. La puerta
 * separa funciones ANADIDAS, nunca capa cosas que ya funcionaban gratis. Quitarle a un
 * cliente algo que ya tenia para cobrarselo despues es la forma mas rapida de perderlo.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Pro {

	/** Opción donde la licencia deja constancia de que el Pro está activo. */
	const OPCION = 'vopi_pro_activo';

	/**
	 * ¿Se está ejecutando el paquete físico de wordpress.org?
	 *
	 * `constant()` evita que el analizador confunda la definición condicional del fichero
	 * principal con una constante que fuese cierta también en el paquete de pago.
	 *
	 * @return bool
	 */
	protected static function es_edicion_wporg() {
		if ( ! defined( 'VOPI_WPORG_FREE' ) ) {
			return false;
		}
		return true === constant( 'VOPI_WPORG_FREE' );
	}

	/**
	 * ¿Esta tienda tiene el Pro?
	 *
	 * @return bool
	 */
	public static function es_pro() {
		// El paquete de wordpress.org no contiene los módulos Pro ni la licencia. Esta salida
		// va antes incluso de leer la opción y no ofrece filtro alguno que pueda reabrirla.
		if ( self::es_edicion_wporg() ) {
			return false;
		}

		$activo = ( 'yes' === get_option( self::OPCION, 'no' ) );

		/**
		 * Permite forzarlo, sobre todo para las pruebas y para el desarrollo.
		 *
		 * @param bool $activo Si el Pro está activo.
		 */
		return (bool) apply_filters( 'vopi_es_pro', $activo );
	}

	/**
	 * Las funciones que trae el Pro, para poder enseñarlas sin prometer de más.
	 *
	 * @return array<string,string> clave => descripción honesta de lo que hace.
	 */
	public static function funciones() {
		// SOLO LO QUE ESTA ESCRITO Y PROBADO. Aqui habia dos lineas mas —adjuntar una foto a
		// la opinion y un informe de productos mal valorados— que sonaban muy bien y no
		// existian en el codigo. Eso es exactamente lo que ya paso en la ficha de veltrio.es
		// con el conector de Quipu: se vendia una funcion que no estaba.
		//
		// Esta lista es la promesa que se le hace a quien va a pagar. Antes de anadir una
		// linea aqui, la funcion tiene que existir, tener su banco de pruebas y estar
		// enchufada a la pantalla de ajustes.
		return array(
			'alerta'       => __( 'Aviso en tu correo en cuanto entra una opinión mala, antes de que se publique, con todo lo necesario para llamar a ese cliente el mismo día.', 'veltrio-verified-reviews-for-woocommerce' ),
			'respuesta'    => __( 'Responde a las opiniones desde aquí. Tu respuesta sale firmada con el nombre de la tienda y la lee todo el que entre en esa ficha.', 'veltrio-verified-reviews-for-woocommerce' ),
			'cupon'        => __( 'Regala un cupón de descuento a quien deja su opinión: la valoración se convierte en la siguiente compra.', 'veltrio-verified-reviews-for-woocommerce' ),
			'recordatorio' => __( 'Segundo aviso a quien no contestó al primero, con el plazo que tú decidas.', 'veltrio-verified-reviews-for-woocommerce' ),
			'exclusion'    => __( 'Deja fuera los productos a los que no toca pedir opinión —un plan de mantenimiento, una suscripción, un servicio recurrente—: ni se les pide reseña ni se muestran en su ficha.', 'veltrio-verified-reviews-for-woocommerce' ),
		);
	}

	/**
	 * A dónde se manda a quien quiere el Pro.
	 *
	 * Se filtra para poder apuntarlo a la ficha exacta del producto en cuanto exista, sin
	 * tocar el plugin ni sacar una versión nueva.
	 *
	 * @return string
	 */
	public static function url_comprar() {
		/**
		 * Permite cambiar el destino del botón de compra.
		 *
		 * @param string $url Página de productos de Veltrio.
		 */
		return apply_filters( 'vopi_url_comprar', 'https://veltrio.es/product/veltrio-opina-opiniones-verificadas-para-woocommerce/' );
	}

	/**
	 * El bloque que se enseña en los ajustes cuando NO hay Pro.
	 *
	 * Se escribe en presente y sin exagerar: es una lista de lo que hace el Pro, no una
	 * promesa de resultados. Y dice con todas las letras que la base seguirá funcionando
	 * igual, porque esa es la duda real de quien lee esto.
	 */
	public static function render_aviso() {
		if ( self::es_pro() ) {
			echo '<div class="notice notice-success inline" style="margin:18px 0;"><p><strong>' .
				esc_html__( 'Veltrio Verified Reviews Pro está activo en esta tienda.', 'veltrio-verified-reviews-for-woocommerce' ) .
				'</strong></p></div>';
			return;
		}

		echo '<div style="margin:18px 0;padding:20px 22px;border:1px solid #dcdcde;border-left:4px solid #7c5cfc;border-radius:8px;background:#fff;">';
		echo '<h3 style="margin:0 0 6px;">' . esc_html__( 'Veltrio Verified Reviews Pro', 'veltrio-verified-reviews-for-woocommerce' ) . '</h3>';
		echo '<p style="margin:0 0 12px;color:#50575e;">' .
			esc_html__( 'Lo que estás usando ahora seguirá funcionando igual y gratis. El Pro añade:', 'veltrio-verified-reviews-for-woocommerce' ) .
			'</p><ul style="margin:0 0 12px 18px;list-style:disc;color:#1d2327;">';
		foreach ( self::funciones() as $texto ) {
			echo '<li style="margin-bottom:6px;">' . esc_html( $texto ) . '</li>';
		}
		echo '</ul>';

		// EL BOTÓN. Sin él, quien lee esto y lo quiere no sabe qué hacer: tiene que salir del
		// panel, buscar la web y encontrar el producto. Cada paso de esos pierde gente.
		printf(
			'<p style="margin:0 0 10px;"><a href="%s" target="_blank" rel="noopener" '
			. 'style="display:inline-block;background:linear-gradient(135deg,#7C5CFC 0%%,#4F35D8 100%%);'
			. 'color:#fff;text-decoration:none;font-weight:600;padding:10px 20px;border-radius:8px;'
			. 'box-shadow:0 4px 14px rgba(124,92,252,0.35);">%s</a></p>',
			esc_url( self::url_comprar() ),
			esc_html__( 'Conseguir Veltrio Verified Reviews Pro', 'veltrio-verified-reviews-for-woocommerce' )
		);

		if ( ! self::es_edicion_wporg() ) {
			echo '<p style="margin:0;color:#646970;font-size:13px;">' .
				esc_html__( 'Se activa pegando tu licencia aquí abajo. No hay que reinstalar nada y lo que ya usas sigue igual.', 'veltrio-verified-reviews-for-woocommerce' ) .
				'</p>';
		}
		echo '</div>';
	}

	/**
	 * El enlace al Pro en la lista de plugins de WordPress.
	 *
	 * Es el sitio donde más gente pasa sin entrar en los ajustes: quien acaba de instalar el
	 * plugin ve esa fila antes que ninguna otra pantalla. Un enlace ahí no molesta a nadie y
	 * es la vía más corta entre «lo tengo puesto» y «lo quiero entero».
	 *
	 * Desaparece en cuanto la tienda tiene el Pro: seguir ofreciendo lo que ya se ha
	 * comprado es la forma más rápida de parecer un plugin que no se entera.
	 *
	 * @param array $enlaces Los que ya hay.
	 * @return array
	 */
	public static function enlaces_del_plugin( $enlaces ) {
		if ( self::es_pro() ) {
			return $enlaces;
		}
		$enlaces[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener" style="color:#7C5CFC;font-weight:600;">%s</a>',
			esc_url( self::url_comprar() ),
			esc_html__( 'Conseguir el Pro', 'veltrio-verified-reviews-for-woocommerce' )
		);
		return $enlaces;
	}
}
