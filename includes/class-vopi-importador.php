<?php
/**
 * Importar opiniones desde otro servicio (Judge.me, Loox, CusRev, WP Reviews…).
 *
 * QUÉ HACE Y POR QUÉ
 *
 * Una tienda que se pasa a Opina no puede empezar de cero: sus reseñas son años de trabajo.
 * Aquí se suben con un CSV (todos esos servicios exportan uno) y se convierten en reseñas
 * nativas de WooCommerce, para que se queden en la tienda pase lo que pase con este plugin.
 *
 * 🔑 LA REGLA QUE NO SE CRUZA — la misma de todo el producto:
 *
 *   NO se cree el «verificada» que traiga el CSV. Que Judge.me diga que una reseña es de
 *   compra verificada no es prueba para NOSOTROS. Cada opinión importada se comprueba contra
 *   los pedidos REALES de esta tienda (VOPI_Prueba::reconciliar): si el correo compró, se le
 *   pone el sello; si no consta, se importa igual pero SIN sello. Nada se pierde, nada se
 *   inventa. Marcar como compra verificada algo que no lo es sería justo lo que este plugin
 *   existe para no hacer.
 *
 * DECISIONES:
 *  - El núcleo (`importar_filas`) trabaja con filas ya leídas, sin fichero, para poder
 *    probarse entero. `importar_csv` solo añade el parseo del texto.
 *  - Se casa el producto por SKU, luego por id, luego por slug. Si no se encuentra, la fila
 *    se salta y se cuenta — no se crea una reseña colgando de la nada.
 *  - Se evita el duplicado: cada reseña importada guarda una huella; reimportar el mismo CSV
 *    no la mete dos veces.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Importador {

	/** Marca la reseña como importada, con el nombre del origen. */
	const META_ORIGEN = '_vopi_importada_de';

	/** Huella para no importar dos veces la misma reseña. */
	const META_HUELLA = '_vopi_import_huella';

	/** Lote de una importación concreta, para poder deshacerla entera. */
	const META_LOTE = '_vopi_import_lote';

	/** Permiso necesario para importar. El mismo que para moderar. */
	const CAP = 'manage_woocommerce';

	/** Tope de tamaño del CSV, para no tragarse un fichero enorme. */
	const MAX_BYTES = 5242880; // 5 MB

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_post_vopi_importar', array( $this, 'procesar_subida' ) );
		add_action( 'admin_post_vopi_importar_deshacer', array( $this, 'deshacer_desde_panel' ) );
	}

	/** Añade la pantalla «Importar opiniones» bajo el menú de Opina. */
	public function menu() {
		add_submenu_page(
			VOPI_Settings::PAGE_SLUG,
			__( 'Importar opiniones', 'veltrio-verified-reviews-for-woocommerce' ),
			__( 'Importar opiniones', 'veltrio-verified-reviews-for-woocommerce' ),
			self::CAP,
			'vopi-importar',
			array( $this, 'pantalla' )
		);
	}

	/**
	 * La pantalla: explica el CSV, deja subirlo y enseña el informe de la última importación.
	 */
	public function pantalla() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$informe = get_transient( 'vopi_import_informe' );
		delete_transient( 'vopi_import_informe' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Importar opiniones de otro servicio', 'veltrio-verified-reviews-for-woocommerce' ); ?></h1>
			<p style="max-width:680px;">
				<?php esc_html_e( 'Sube el CSV que exportas de Judge.me, Loox, CusRev u otro plugin. Cada opinión se guarda como reseña nativa de WooCommerce y se comprueba contra tus pedidos: si el correo compró, se marca como compra verificada; si no consta, se importa igual, sin sello. No se pierde ninguna y no se inventa nada.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
			</p>
			<p style="max-width:680px;color:#646970;font-size:13px;">
				<?php esc_html_e( 'Columnas que reconoce (en cualquier orden): SKU o id de producto, correo del cliente, valoración (1-5), texto y fecha. Los nombres de columna de cada servicio se detectan solos.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
			</p>

			<?php if ( is_array( $informe ) && isset( $informe['deshecho'] ) ) : ?>
				<div class="notice notice-info inline" style="margin:14px 0;padding:12px 16px;">
					<p><?php printf( /* translators: %d: número de reseñas retiradas. */ esc_html__( 'Importación deshecha: se han quitado %d reseñas. Las demás no se han tocado.', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['deshecho'] ); ?></p>
				</div>
			<?php elseif ( is_array( $informe ) ) : ?>
				<div class="notice notice-success inline" style="margin:14px 0;padding:12px 16px;">
					<p><strong><?php esc_html_e( 'Importación terminada:', 'veltrio-verified-reviews-for-woocommerce' ); ?></strong></p>
					<ul style="list-style:disc;margin:6px 0 6px 20px;">
						<li><?php printf( /* translators: %d: número de reseñas creadas. */ esc_html__( '%d reseñas creadas', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['creadas'] ); ?>
							— <strong><?php printf( /* translators: %d: número de reseñas verificadas. */ esc_html__( '%d verificadas', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['verificadas'] ); ?></strong>,
							<?php printf( /* translators: %d: número de reseñas sin verificar. */ esc_html__( '%d sin verificar', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['sin_verificar'] ); ?></li>
						<?php if ( $informe['sin_producto'] ) : ?><li><?php printf( /* translators: %d: número de reseñas sin producto. */ esc_html__( '%d no se pudieron asignar a un producto', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['sin_producto'] ); ?></li><?php endif; ?>
						<?php if ( $informe['duplicadas'] ) : ?><li><?php printf( /* translators: %d: número de reseñas duplicadas. */ esc_html__( '%d ya estaban importadas (no se repiten)', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['duplicadas'] ); ?></li><?php endif; ?>
						<?php if ( $informe['errores'] ) : ?><li><?php printf( /* translators: %d: número de filas incompletas. */ esc_html__( '%d filas con datos incompletos', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['errores'] ); ?></li><?php endif; ?>
					</ul>
					<?php if ( ! empty( $informe['lote'] ) && (int) $informe['creadas'] > 0 ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:6px;"
							onsubmit="return confirm('<?php echo esc_js( __( '¿Seguro? Se borrarán solo las reseñas de ESTA importación. Las de siempre no se tocan.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>');">
							<input type="hidden" name="action" value="vopi_importar_deshacer">
							<input type="hidden" name="lote" value="<?php echo esc_attr( $informe['lote'] ); ?>">
							<?php wp_nonce_field( 'vopi_importar_deshacer' ); ?>
							<button type="submit" class="button button-small">
								<?php printf( /* translators: %d: número de reseñas de esta importación. */ esc_html__( 'Deshacer esta importación (%d reseñas)', 'veltrio-verified-reviews-for-woocommerce' ), (int) $informe['creadas'] ); ?>
							</button>
						</form>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="margin-top:16px;">
				<input type="hidden" name="action" value="vopi_importar">
				<?php wp_nonce_field( 'vopi_importar' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="vopi_csv"><?php esc_html_e( 'Fichero CSV', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td><input type="file" id="vopi_csv" name="vopi_csv" accept=".csv,text/csv" required></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'De dónde vienen', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
						<td><input type="text" name="origen" class="regular-text" placeholder="Judge.me, Loox, CusRev…"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Publicar al importar', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
						<td><label><input type="checkbox" name="aprobar" value="yes" checked>
							<?php esc_html_e( 'Sí (ya eran públicas en el otro servicio). Desmárcalo para revisarlas antes.', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button( __( 'Importar opiniones', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Recibe el CSV subido, comprueba permisos y tamaño, importa y vuelve con el informe.
	 */
	public function procesar_subida() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'No tienes permisos para importar opiniones.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}
		check_admin_referer( 'vopi_importar' );

		$vuelta = admin_url( 'admin.php?page=vopi-importar' );
		$archivo = array();
		if ( isset( $_FILES['vopi_csv'] ) && is_array( $_FILES['vopi_csv'] ) ) {
			$archivo = $_FILES['vopi_csv']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES no está escapado y la ruta temporal se valida con is_uploaded_file() antes de leerla.
		}

		if ( ! self::subida_valida( $archivo ) || ! is_uploaded_file( $archivo['tmp_name'] ) ) {
			set_transient( 'vopi_import_informe', array( 'creadas' => 0, 'verificadas' => 0, 'sin_verificar' => 0, 'sin_producto' => 0, 'duplicadas' => 0, 'errores' => 1 ), 60 );
			wp_safe_redirect( $vuelta );
			exit;
		}
		if ( (int) $archivo['size'] > self::MAX_BYTES ) {
			wp_die( esc_html__( 'El fichero es demasiado grande.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}

		$contenido = file_get_contents( $archivo['tmp_name'] );
		$origen    = isset( $_POST['origen'] ) ? sanitize_text_field( wp_unslash( $_POST['origen'] ) ) : '';
		$aprobar   = isset( $_POST['aprobar'] ) && 'yes' === $_POST['aprobar'];

		$informe = self::importar_csv( (string) $contenido, array( 'origen' => $origen, 'aprobar' => $aprobar ) );

		set_transient( 'vopi_import_informe', $informe, 60 );
		wp_safe_redirect( $vuelta );
		exit;
	}

	/**
	 * Deshace una importación desde el botón del panel.
	 */
	public function deshacer_desde_panel() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}
		check_admin_referer( 'vopi_importar_deshacer' );

		$lote = isset( $_POST['lote'] ) ? sanitize_text_field( wp_unslash( $_POST['lote'] ) ) : '';
		$n    = self::deshacer( $lote );

		set_transient( 'vopi_import_informe', array(
			'creadas' => 0, 'verificadas' => 0, 'sin_verificar' => 0, 'sin_producto' => 0,
			'duplicadas' => 0, 'errores' => 0, 'lote' => '',
			'deshecho' => $n,
		), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=vopi-importar' ) );
		exit;
	}

	/** Nombres de columna que aceptamos para cada campo (en minúsculas). */
	private static function alias() {
		return array(
			'producto' => array( 'sku', 'product_sku', 'product', 'product_id', 'product_handle', 'handle', 'product_slug', 'slug', 'id' ),
			'autor'    => array( 'author', 'reviewer', 'reviewer_name', 'name', 'nombre', 'customer', 'autor' ),
			'email'    => array( 'email', 'reviewer_email', 'author_email', 'customer_email', 'correo' ),
			'nota'     => array( 'rating', 'score', 'stars', 'estrellas', 'puntuacion', 'nota' ),
			'texto'    => array( 'body', 'review', 'content', 'text', 'comment', 'texto', 'opinion', 'reseña', 'review_content', 'review_body' ),
			'fecha'    => array( 'date', 'created_at', 'review_date', 'fecha', 'published_at', 'time', 'timestamp' ),
		);
	}

	/**
	 * Importa un CSV entero (texto). Devuelve el informe.
	 *
	 * @param string $contenido Texto del CSV.
	 * @param array  $opts      Opciones (origen, aprobar).
	 * @return array Informe.
	 */
	public static function importar_csv( $contenido, $opts = array() ) {
		$filas = self::parsear_csv( (string) $contenido );
		return self::importar_filas( $filas, $opts );
	}

	/**
	 * Convierte el texto CSV en filas asociativas con las claves ya normalizadas.
	 *
	 * @param string $contenido Texto del CSV.
	 * @return array<int,array<string,string>>
	 */
	public static function parsear_csv( $contenido ) {
		$contenido = (string) $contenido;
		// Excel para Windows todavía exporta con frecuencia en Windows-1252. WordPress
		// descarta las cadenas que no son UTF-8 al sanearlas, de modo que sin convertir aquí
		// «José» u «opinión» terminaban como texto vacío sin ningún aviso al comerciante.
		$es_utf8 = function_exists( 'mb_check_encoding' )
			? mb_check_encoding( $contenido, 'UTF-8' )
			: 1 === preg_match( '//u', $contenido );
		if ( ! $es_utf8 ) {
			if ( function_exists( 'mb_convert_encoding' ) ) {
				$contenido = mb_convert_encoding( $contenido, 'UTF-8', 'Windows-1252' );
			} elseif ( function_exists( 'iconv' ) ) {
				$convertido = iconv( 'Windows-1252', 'UTF-8//IGNORE', $contenido );
				if ( false !== $convertido ) {
					$contenido = $convertido;
				}
			}
		}

		$contenido = str_replace( array( "\r\n", "\r" ), "\n", $contenido );
		$lineas    = array_values( array_filter( explode( "\n", $contenido ), static function ( $l ) {
			return '' !== trim( $l );
		} ) );
		if ( empty( $lineas ) ) {
			return array();
		}

		// 3-sep-2026. EL CUARTO PARAMETRO NO ES COSMETICA: `str_getcsv()` sin el usa `\` como
		// caracter de escape, y eso no es CSV de verdad — RFC 4180 no tiene escape, las
		// comillas se doblan. PHP lo arrastra por historia, lo marca OBSOLETO desde 8.4 y
		// cambia el comportamiento por defecto en PHP 9.
		//
		// Pero el motivo para tocarlo hoy no es el aviso del interprete: es que YA parte mal
		// las resenas. Una que acabe en barra invertida —una ruta de Windows, un final de
		// frase— hace que la comilla de cierre se lea como escapada, el campo no se cierra y
		// **se traga la columna siguiente**: el texto se lleva la fecha dentro y la fecha se
		// queda vacia. Sin error, sin aviso: la resena se importa mal y nadie lo ve.
		//
		// Con `''` no hay caracter de escape, que es el comportamiento correcto y el que
		// tendra PHP 9. Se pasan los cuatro argumentos posicionales porque el parametro con
		// nombre no existe en PHP 7.4, que es lo que declara este plugin.
		$cabeceras = array_map(
			static function ( $c ) {
				return strtolower( trim( $c ) );
			},
			str_getcsv( array_shift( $lineas ), ',', '"', '' )
		);

		$filas = array();
		foreach ( $lineas as $linea ) {
			$celdas = str_getcsv( $linea, ',', '"', '' );
			$fila   = array();
			foreach ( $cabeceras as $i => $clave ) {
				$fila[ $clave ] = isset( $celdas[ $i ] ) ? trim( $celdas[ $i ] ) : '';
			}
			$filas[] = $fila;
		}
		return $filas;
	}

	/**
	 * Importa una lista de filas ya leídas. Es el núcleo, y por eso se prueba entero.
	 *
	 * @param array $filas Filas asociativas.
	 * @param array $opts  origen (string), aprobar (bool, por defecto true).
	 * @return array{total:int,creadas:int,verificadas:int,sin_verificar:int,sin_producto:int,duplicadas:int,errores:int,detalle:array}
	 */
	public static function importar_filas( $filas, $opts = array() ) {
		$origen  = isset( $opts['origen'] ) ? sanitize_text_field( (string) $opts['origen'] ) : 'otro servicio';
		$aprobar = ! isset( $opts['aprobar'] ) || $opts['aprobar'];
		// Cada importación es un LOTE con su etiqueta. Así, si al comerciante no le convence,
		// puede deshacer ESA importación entera sin tocar sus reseñas de siempre.
		$lote = isset( $opts['lote'] ) ? (string) $opts['lote'] : 'imp' . time() . substr( md5( uniqid( '', true ) ), 0, 6 );

		$r = array(
			'total'         => 0,
			'creadas'       => 0,
			'verificadas'   => 0,
			'sin_verificar' => 0,
			'sin_producto'  => 0,
			'duplicadas'    => 0,
			'errores'       => 0,
			'lote'          => $lote,
			'detalle'       => array(),
		);

		foreach ( (array) $filas as $fila ) {
			$r['total']++;

			$nota           = self::a_nota( self::campo( $fila, 'nota' ) );
			$texto_original = self::campo( $fila, 'texto' );
			$email_original = self::campo( $fila, 'email' );
			$texto          = sanitize_textarea_field( $texto_original );
			$autor          = sanitize_text_field( self::campo( $fila, 'autor' ) );
			$email          = sanitize_email( $email_original );
			if ( ! is_email( $email ) ) {
				$email = '';
			}

			// Una reseña sin nota no es una reseña. Se cuenta como error y se sigue.
			if ( $nota <= 0 ) {
				$r['errores']++;
				$r['detalle'][] = __( 'Fila sin valoración válida (1-5): se salta.', 'veltrio-verified-reviews-for-woocommerce' );
				continue;
			}

			$pid = self::encontrar_producto( $fila );
			if ( $pid <= 0 ) {
				$r['sin_producto']++;
				$r['detalle'][] = sprintf(
					/* translators: %s: identificador de producto que no se encontró. */
					__( 'No se encontró el producto «%s»: la reseña no se importa.', 'veltrio-verified-reviews-for-woocommerce' ),
					self::campo( $fila, 'producto' )
				);
				continue;
			}

			$fecha = self::a_fecha( self::campo( $fila, 'fecha' ) );
			// Compatibilidad con 0.18.3: la huella se calculaba sobre los valores originales ya
			// normalizados por `campo()` (trim), antes de sanear lo que se guarda. Cambiarla al
			// texto saneado haría que un CSV ya importado volviese a crear todas esas reseñas.
			$huella = md5( $pid . '|' . strtolower( $email_original ) . '|' . $nota . '|' . $texto_original . '|' . $fecha );

			if ( self::ya_importada( $huella ) ) {
				$r['duplicadas']++;
				continue;
			}

			$cid = wp_insert_comment(
				array(
					'comment_post_ID'      => $pid,
					'comment_author'       => $autor ?: __( 'Cliente', 'veltrio-verified-reviews-for-woocommerce' ),
					'comment_author_email' => $email,
					'comment_content'      => $texto,
					'comment_type'         => 'review',
					'comment_approved'     => $aprobar ? 1 : 0,
					'comment_date'         => $fecha,
					'comment_date_gmt'     => $fecha,
				)
			);

			if ( ! $cid ) {
				$r['errores']++;
				$r['detalle'][] = __( 'No se pudo crear una de las reseñas (fallo al guardar).', 'veltrio-verified-reviews-for-woocommerce' );
				continue;
			}

			add_comment_meta( $cid, 'rating', $nota );
			add_comment_meta( $cid, self::META_ORIGEN, $origen );
			add_comment_meta( $cid, self::META_HUELLA, $huella );
			add_comment_meta( $cid, self::META_LOTE, $lote );
			$r['creadas']++;

			// LA COMPROBACIÓN HONRADA: contra los pedidos reales, no contra lo que diga el CSV.
			if ( current_user_can( self::CAP ) && class_exists( 'VOPI_Prueba' ) && VOPI_Prueba::reconciliar( $cid ) > 0 ) {
				$r['verificadas']++;
			} else {
				$r['sin_verificar']++;
			}
		}

		return $r;
	}

	/**
	 * Deshace una importación entera: borra SOLO las reseñas de ese lote.
	 *
	 * La red de seguridad. Como cada reseña importada lleva su etiqueta de lote, esto no puede
	 * tocar ni una reseña de las de siempre: solo se van las de esa importación concreta.
	 *
	 * @param string $lote Etiqueta del lote.
	 * @return int Cuántas se borraron.
	 */
	public static function deshacer( $lote ) {
		$lote = (string) $lote;
		if ( '' === $lote ) {
			return 0;
		}
		$revs = get_comments(
			array(
				'type'       => 'review',
				'meta_key'   => self::META_LOTE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $lote,           // phpcs:ignore WordPress.DB.SlowDBQuery
				'number'     => 0,
			)
		);
		$n = 0;
		foreach ( (array) $revs as $c ) {
			if ( wp_delete_comment( (int) $c->comment_ID, true ) ) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Busca el producto de una fila: por SKU, por id, por slug. 0 si no aparece.
	 *
	 * @param array $fila Fila.
	 * @return int
	 */
	protected static function encontrar_producto( $fila ) {
		$ref = self::campo( $fila, 'producto' );
		if ( '' === $ref ) {
			return 0;
		}

		// 1) SKU.
		if ( function_exists( 'wc_get_product_id_by_sku' ) ) {
			$id = (int) wc_get_product_id_by_sku( $ref );
			if ( $id > 0 ) {
				return $id;
			}
		}

		// 2) Id numérico, si de verdad es un producto.
		if ( ctype_digit( (string) $ref ) ) {
			$p = wc_get_product( (int) $ref );
			if ( $p ) {
				return (int) $ref;
			}
		}

		// 3) Slug del producto.
		if ( function_exists( 'get_page_by_path' ) ) {
			$post = get_page_by_path( $ref, OBJECT, 'product' );
			if ( $post && ! empty( $post->ID ) ) {
				return (int) $post->ID;
			}
		}

		return 0;
	}

	/**
	 * ¿Ya hay una reseña importada con esta huella?
	 *
	 * @param string $huella Huella.
	 * @return bool
	 */
	protected static function ya_importada( $huella ) {
		$hay = get_comments(
			array(
				'type'       => 'review',
				'meta_key'   => self::META_HUELLA, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $huella,           // phpcs:ignore WordPress.DB.SlowDBQuery
				'number'     => 1,
				'count'      => true,
			)
		);
		return (int) $hay > 0;
	}

	/** Normaliza la nota a un entero 1-5, o 0 si no vale. */
	protected static function a_nota( $valor ) {
		$n = (int) round( (float) str_replace( ',', '.', (string) $valor ) );
		return ( $n >= 1 && $n <= 5 ) ? $n : 0;
	}

	/** Normaliza la fecha a 'Y-m-d H:i:s'. Si no se entiende, ahora. */
	protected static function a_fecha( $valor ) {
		$valor = trim( (string) $valor );
		$ts    = '' !== $valor ? strtotime( $valor ) : false;
		if ( ! $ts ) {
			$ts = time();
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/** Lee un campo de la fila probando sus alias. */
	protected static function campo( $fila, $canonico ) {
		$alias = self::alias();
		foreach ( $alias[ $canonico ] as $clave ) {
			if ( isset( $fila[ $clave ] ) && '' !== trim( (string) $fila[ $clave ] ) ) {
				return trim( (string) $fila[ $clave ] );
			}
		}
		return '';
	}

	/**
	 * ¿Trae la subida una ruta temporal de texto y un tamaño numérico?
	 *
	 * Un formulario manipulado puede mandar `vopi_csv[tmp_name][]`: pasar ese array a
	 * is_uploaded_file() es un error fatal en PHP 8 (CodeRabbit, PR #5).
	 *
	 * @param mixed $archivo Entrada de $_FILES.
	 * @return bool
	 */
	public static function subida_valida( $archivo ) {
		return is_array( $archivo )
			&& isset( $archivo['tmp_name'], $archivo['size'] )
			&& is_string( $archivo['tmp_name'] )
			&& '' !== $archivo['tmp_name']
			&& is_numeric( $archivo['size'] )
			&& ( ! isset( $archivo['error'] ) || is_numeric( $archivo['error'] ) );
	}
}
