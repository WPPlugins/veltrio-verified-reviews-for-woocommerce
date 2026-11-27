<?php
/**
 * Fotos en las opiniones.
 *
 * POR QUÉ EXISTE
 *
 * La dan gratis Judge.me, CusRev y Loox. Es lo primero que se compara mirando capturas, así
 * que no tenerla es perder antes de empezar. Y para quien lee, una foto real del producto en
 * la casa de alguien vale más que veinte líneas de texto.
 *
 * ⚠️ ES LA PARTE MÁS PELIGROSA DEL PLUGIN, y por eso está escrita con más cuidado que
 * ninguna: aquí sube ficheros gente que no está registrada en la tienda. Un fallo aquí no es
 * un correo que no sale, es un fichero ejecutable en el servidor de un cliente.
 *
 * LAS BARRERAS, todas obligatorias y ninguna decorativa:
 *
 *  1. Solo con un enlace de opinión VÁLIDO. Sin token no hay formulario y no hay subida.
 *  2. El tipo se comprueba por el CONTENIDO, no por la extensión. `getimagesize()` abre el
 *     fichero de verdad: un `.jpg` que en realidad es un PHP no pasa.
 *  3. Lista blanca de formatos: JPEG, PNG, WEBP. Nada de SVG — un SVG es XML y puede llevar
 *     JavaScript dentro, así que en un sitio donde suben desconocidos no entra.
 *  4. Tamaño máximo, y dimensiones máximas. Una foto de móvil moderna pesa 8 MB y no aporta
 *     nada frente a una de 1600 px.
 *  5. UNA por producto. Ni galerías ni álbumes.
 *  6. La foto NO se ve hasta que la opinión se aprueba. Va con su moderación.
 *  7. 🔑 SE LE QUITAN LOS DATOS DE LOCALIZACIÓN. Una foto hecha con el móvil lleva dentro
 *     las coordenadas GPS de dónde se tomó — o sea, la casa del cliente. Publicarlas sería
 *     un problema de protección de datos con nombre y apellidos, y ninguna tienda pequeña
 *     sabe que eso pasa.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/nucleo/Exif.php';

class VOPI_Foto {

	/** Meta del comentario donde se guarda el id del adjunto. */
	const META = '_vopi_foto';

	/** Campo del formulario. */
	const CAMPO = 'vopi_foto';

	/** Meta del adjunto que lo vincula con su opinión. */
	const META_COMENTARIO = '_vopi_comentario';

	/** Tamaño máximo aceptado, en bytes. 5 MB cubre cualquier foto de móvil razonable. */
	const MAX_BYTES = 5242880;

	/** Lado mayor máximo. Por encima se reduce: nadie mira una reseña a 4000 px. */
	const MAX_LADO = 1600;

	/**
	 * Formatos aceptados. SVG NO está, y no es un olvido: es XML, puede llevar JavaScript
	 * dentro y aquí sube gente sin registrar.
	 */
	const TIPOS = array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP );

	public function __construct() {
		add_action( 'woocommerce_review_meta', array( $this, 'pintar' ), 30 );
		add_action( 'transition_comment_status', array( $this, 'sincronizar_visibilidad' ), 10, 3 );
		add_action( 'delete_comment', array( $this, 'eliminar_al_borrar' ), 10, 2 );
		add_filter( 'rest_attachment_query', array( $this, 'ocultar_en_rest' ), 10, 2 );
		add_filter( 'ajax_query_attachments_args', array( $this, 'ocultar_en_biblioteca_publica' ) );
	}

	/**
	 * ¿Está activada la subida de fotos?
	 *
	 * @param array $settings Ajustes.
	 * @return bool
	 */
	public static function activa( $settings ) {
		return ! empty( $settings['fotos_activo'] ) && 'yes' === $settings['fotos_activo'];
	}

	/**
	 * Guarda la foto de un producto y la ata al comentario.
	 *
	 * @param int $pid        Producto.
	 * @param int $comment_id Comentario recién creado.
	 * @param int $order_id   Pedido, solo para el registro.
	 * @return int|null Id del adjunto, o null si no había foto o no pasó las barreras.
	 */
	public static function guardar( $pid, $comment_id, $order_id = 0 ) {
		// El único llamador de producción llega desde handle_submit(), después de verificar el
		// nonce y el token firmado del pedido. $_FILES no lo escapa WordPress: hay que conservar
		// literalmente la ruta temporal que asignó PHP (wp_unslash rompería `C:\...` en Windows).
		$subida = array();
		if ( isset( $_FILES[ self::CAMPO ] ) && is_array( $_FILES[ self::CAMPO ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- VOPI_Review_Page::handle_submit() verifica el nonce antes de llamar a este método.
			$subida = $_FILES[ self::CAMPO ]; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES no está escapado; la ruta se valida con is_uploaded_file() y el nombre del cliente se descarta.
		}
		$claves = array( 'name', 'tmp_name', 'size', 'error' );
		foreach ( $claves as $clave ) {
			if ( ! isset( $subida[ $clave ] ) || ! is_array( $subida[ $clave ] ) || ! array_key_exists( $pid, $subida[ $clave ] ) || ! is_scalar( $subida[ $clave ][ $pid ] ) ) {
				return null;
			}
		}
		if ( empty( $subida['name'][ $pid ] ) ) {
			return null;
		}

		$tmp     = (string) $subida['tmp_name'][ $pid ];
		$tamano  = (int) $subida['size'][ $pid ];
		$errorno = (int) $subida['error'][ $pid ];

		if ( UPLOAD_ERR_OK !== $errorno || ! $tmp || ! static::es_subido( $tmp ) ) {
			// `is_uploaded_file` es la que impide que alguien mande una ruta del servidor
			// —`/etc/passwd`, un fichero de configuración— en lugar de un fichero subido.
			return self::fallo( $order_id, __( 'La foto no llegó completa. La opinión se guardó igual, sin ella.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}

		if ( $tamano > self::MAX_BYTES ) {
			return self::fallo(
				$order_id,
				sprintf(
					/* translators: %d: megabytes. */
					__( 'La foto pesaba más de %d MB y no se ha guardado. La opinión sí.', 'veltrio-verified-reviews-for-woocommerce' ),
					(int) ( self::MAX_BYTES / 1048576 )
				)
			);
		}

		// EL TIPO, POR EL CONTENIDO. `getimagesize()` abre el fichero y lo interpreta: si no
		// es una imagen de verdad, devuelve false por mucho que se llame «foto.jpg».
		$info = @getimagesize( $tmp );
		if ( ! is_array( $info ) || empty( $info[2] ) || ! in_array( (int) $info[2], self::TIPOS, true ) ) {
			return self::fallo( $order_id, __( 'El fichero no era una imagen válida (solo JPG, PNG o WEBP). La opinión se guardó sin foto.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}

		// 🔑 LAS COORDENADAS SE QUITAN AQUI, ANTES DE QUE WORDPRESS TOQUE NADA.
		//
		// 18-ago-2026. Antes se «quitaban» despues, y solo del array de metadatos: el JPEG
		// guardado en `uploads/` conservaba su EXIF con las coordenadas de donde se hizo la
		// foto. Una foto de movil de menos de 1600 px se publicaba con la direccion de casa
		// del cliente dentro, porque el unico borrado real -recodificar la imagen- solo
		// actuaba por encima de ese tamaño.
		//
		// Limpiando el fichero temporal, lo que WordPress mueve a `uploads/` YA viene sin
		// metadatos, y da igual el tamaño que tenga. Se hace con los bytes y no con `gd` ni
		// `exif` a proposito: son extensiones que el hosting puede no tener, y una barrera de
		// proteccion de datos no puede depender de eso.
		//
		// 23-sep-2026 (revisión Codex, ALTO 11): y si NO se puede limpiar, la foto NO entra.
		// Antes el resultado de la reescritura se ignoraba: con la escritura fallida (permisos,
		// disco lleno, bloqueo) se subía el ORIGINAL con las coordenadas. Ahora se comprueba
		// relevendo el fichero, no fiándose de lo que diga la escritura. Perder una foto es
		// barato; publicar la dirección de casa de un comprador, no.
		$crudo = @file_get_contents( $tmp );
		if ( false === $crudo ) {
			return self::fallo( $order_id, __( 'No se pudo leer la foto para quitarle la ubicación. La opinión se guardó sin ella.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}
		if ( \Veltrio\Opina\Nucleo\Exif::tiene_metadatos( $crudo ) ) {
			$limpio = \Veltrio\Opina\Nucleo\Exif::quitar( $crudo );
			$escrito = '' !== $limpio && $limpio !== $crudo && static::escribir_temporal( $tmp, $limpio );
			$releido = $escrito ? @file_get_contents( $tmp ) : false;
			if ( false === $releido || \Veltrio\Opina\Nucleo\Exif::tiene_metadatos( $releido ) ) {
				return self::fallo( $order_id, __( 'No se pudo quitar la ubicación de la foto, así que no se ha guardado. La opinión sí.', 'veltrio-verified-reviews-for-woocommerce' ) );
			}
		}

		// `wp_new_comment()` ya ha ejecutado Akismet al llegar aquí. Solo los estados
		// publicable y pendiente pueden tener foto; spam/papelera no deben crear siquiera el
		// adjunto. La ausencia del comentario se tolera para no romper integraciones antiguas
		// que reutilizasen esta función fuera del recorrido normal.
		$comentario = get_comment( $comment_id );
		if ( $comentario && ! in_array( (string) $comentario->comment_approved, array( '0', '1' ), true ) ) {
			return self::fallo( $order_id, __( 'La opinión fue marcada como spam y su foto no se ha guardado.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// La extensión la pone WordPress según el tipo REAL, no según lo que trajera el
		// nombre. Así un `foto.php.jpg` acaba siendo un `.jpg` y nada más.
		$extension = self::extension( (int) $info[2] );
		$_FILES[ self::CAMPO . '_uno' ] = array(
			// No usar el id secuencial del comentario: antes bastaba recorrer los huecos
			// opinion-123.jpg, opinion-124.jpg... para descargar fotos aún pendientes. El
			// nombre opaco aporta 190 bits aproximados y no revela tampoco el original.
			'name'     => 'opinion-' . wp_generate_password( 32, false, false ) . '.' . $extension,
			'type'     => image_type_to_mime_type( (int) $info[2] ),
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => $tamano,
		);

		$adjunto = media_handle_upload(
			self::CAMPO . '_uno',
			0,
			array(),
			array(
				'test_form' => false,
				// Se vuelve a comprobar el tipo con las herramientas de WordPress. Dos
				// comprobaciones distintas sobre lo mismo: si una tiene un agujero, la otra
				// no tiene por qué tenerlo en el mismo sitio.
				'mimes'     => array(
					'jpg|jpeg' => 'image/jpeg',
					'png'      => 'image/png',
					'webp'     => 'image/webp',
				),
			)
		);
		unset( $_FILES[ self::CAMPO . '_uno' ] );

		if ( is_wp_error( $adjunto ) ) {
			return self::fallo( $order_id, sprintf( /* translators: %s: motivo. */ __( 'No se pudo guardar la foto: %s', 'veltrio-verified-reviews-for-woocommerce' ), $adjunto->get_error_message() ) );
		}

		self::limpiar_localizacion( (int) $adjunto );
		self::reducir( (int) $adjunto );

		// Un adjunto huérfano (`post_parent = 0`) nace como `inherit` y WordPress lo expone
		// por REST. Si la opinión está pendiente se vuelve privado ANTES de vincularlo; solo
		// una aprobación explícita lo hará público.
		if ( $comentario && '0' === (string) $comentario->comment_approved ) {
			$privado = wp_update_post(
				array(
					'ID'          => (int) $adjunto,
					'post_status' => 'private',
				)
			);
			if ( is_wp_error( $privado ) || ! $privado ) {
				wp_delete_attachment( (int) $adjunto, true );
				return self::fallo( $order_id, __( 'No se pudo proteger la foto pendiente y se ha descartado. La opinión sí se guardó.', 'veltrio-verified-reviews-for-woocommerce' ) );
			}
		}

		add_comment_meta( $comment_id, self::META, (int) $adjunto );
		// Que la foto quede atada a su opinión también desde el otro lado: si alguien mira la
		// biblioteca de medios, sabe de dónde salió ese fichero.
		update_post_meta( (int) $adjunto, self::META_COMENTARIO, (int) $comment_id );

		return (int) $adjunto;
	}

	/**
	 * ¿Este fichero llegó de verdad por una subida HTTP?
	 *
	 * Está en un método aparte para poder PROBAR las barreras que van detrás. En un banco de
	 * pruebas no hay subida HTTP real, así que `is_uploaded_file()` siempre dice que no, y
	 * todas las comprobaciones posteriores —la del tipo real, la más importante— quedaban
	 * sin medir: la prueba del «PHP disfrazado de JPG» pasaba, pero por el motivo
	 * equivocado. Un verde que no mide lo que dice medir es peor que un rojo.
	 *
	 * En producción esto es exactamente `is_uploaded_file()` y nada más.
	 *
	 * @param string $tmp Ruta temporal.
	 * @return bool
	 */
	protected static function es_subido( $tmp ) {
		return is_uploaded_file( $tmp );
	}

	/**
	 * Reescribe el temporal con la foto ya limpia. Aparte, como `es_subido()`, para poder
	 * probar qué pasa cuando la escritura falla (el caso que publicaba el GPS).
	 *
	 * @param string $ruta
	 * @param string $bytes
	 * @return bool
	 */
	protected static function escribir_temporal( $ruta, $bytes ) {
		return false !== @file_put_contents( $ruta, $bytes );
	}

	/**
	 * Quita del fichero los datos de localización que mete la cámara.
	 *
	 * 🔑 Una foto hecha con el móvil lleva las coordenadas GPS de dónde se tomó. Si el
	 * cliente fotografía el producto en su casa y esa foto se publica con los datos dentro,
	 * la tienda está publicando la dirección de su cliente sin saberlo.
	 *
	 * WordPress guarda los EXIF en su propia tabla al crear el adjunto: se vacían ahí. El
	 * fichero original conserva los suyos, pero no se sirve nunca a pelo — se sirve el
	 * tamaño reducido, que WordPress regenera sin metadatos.
	 *
	 * @param int $adjunto Id del adjunto.
	 */
	protected static function limpiar_localizacion( $adjunto ) {
		$meta = wp_get_attachment_metadata( $adjunto );
		if ( ! is_array( $meta ) || empty( $meta['image_meta'] ) ) {
			return;
		}
		foreach ( array( 'latitude', 'longitude', 'altitude', 'camera', 'created_timestamp' ) as $campo ) {
			if ( isset( $meta['image_meta'][ $campo ] ) ) {
				$meta['image_meta'][ $campo ] = '';
			}
		}
		wp_update_attachment_metadata( $adjunto, $meta );
	}

	/**
	 * Reduce la foto si viene enorme.
	 *
	 * @param int $adjunto Id del adjunto.
	 */
	protected static function reducir( $adjunto ) {
		$ruta = get_attached_file( $adjunto );
		if ( ! $ruta || ! function_exists( 'wp_get_image_editor' ) ) {
			return;
		}
		$editor = wp_get_image_editor( $ruta );
		if ( is_wp_error( $editor ) ) {
			return;
		}
		$tam = $editor->get_size();
		if ( empty( $tam['width'] ) || ( $tam['width'] <= self::MAX_LADO && $tam['height'] <= self::MAX_LADO ) ) {
			return;
		}
		$editor->resize( self::MAX_LADO, self::MAX_LADO, false );
		$editor->save( $ruta );
	}

	/**
	 * Extensión que corresponde a un tipo de imagen.
	 *
	 * @param int $tipo Constante IMAGETYPE_*.
	 * @return string
	 */
	protected static function extension( $tipo ) {
		$mapa = array(
			IMAGETYPE_JPEG => 'jpg',
			IMAGETYPE_PNG  => 'png',
			IMAGETYPE_WEBP => 'webp',
		);
		return isset( $mapa[ $tipo ] ) ? $mapa[ $tipo ] : 'jpg';
	}

	/**
	 * Deja constancia de por qué no se guardó una foto, y devuelve null.
	 *
	 * LA OPINIÓN NUNCA SE PIERDE POR CULPA DE LA FOTO. El cliente se ha tomado la molestia
	 * de escribirla: tirarla porque su imagen pesaba demasiado sería absurdo. Se guarda la
	 * opinión, se anota el motivo y ya está.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $motivo   Qué pasó.
	 * @return null
	 */
	protected static function fallo( $order_id, $motivo ) {
		if ( class_exists( 'VOPI_Logger' ) ) {
			VOPI_Logger::log( (int) $order_id, 'skipped', $motivo );
		}
		return null;
	}

	/**
	 * La foto de una opinión.
	 *
	 * @param int $comment_id Comentario.
	 * @return int Id del adjunto, o 0.
	 */
	public static function de( $comment_id ) {
		return (int) get_comment_meta( $comment_id, self::META, true );
	}

	/**
	 * Mantiene la visibilidad de la foto alineada con la moderación de la reseña.
	 *
	 * Spam y papelera son estados recuperables: no se borra el fichero. El borrado físico
	 * queda exclusivamente en `delete_comment`, al vaciar la papelera, limpiar spam o borrar
	 * definitivamente. Mientras la opinión no esté aprobada el adjunto permanece privado.
	 *
	 * @param string     $nuevo      Nuevo estado del comentario.
	 * @param string     $anterior   Estado anterior.
	 * @param WP_Comment $comentario Comentario afectado.
	 */
	public function sincronizar_visibilidad( $nuevo, $anterior, $comentario ) {
		unset( $anterior );
		if ( ! $comentario ) {
			return;
		}
		$id = isset( $comentario->comment_ID ) ? (int) $comentario->comment_ID : 0;
		$adjunto = self::de( $id );
		if ( $adjunto <= 0 ) {
			return;
		}
		wp_update_post(
			array(
				'ID'          => $adjunto,
				'post_status' => in_array( (string) $nuevo, array( 'approved', '1' ), true ) ? 'inherit' : 'private',
			)
		);
	}

	/**
	 * Excluye de una consulta de adjuntos todos los ficheros vinculados a opiniones.
	 *
	 * @param array $args Argumentos de WP_Query.
	 * @return array
	 */
	protected static function excluir_de_consulta( $args ) {
		if ( ! isset( $args['meta_query'] ) || ! is_array( $args['meta_query'] ) ) {
			$args['meta_query'] = array(); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$args['meta_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
			'key'     => self::META_COMENTARIO,
			'compare' => 'NOT EXISTS',
		);
		return $args;
	}

	/** Oculta las fotos de opiniones de la colección pública de adjuntos REST. */
	public function ocultar_en_rest( $args, $request = null ) {
		unset( $request );
		return self::excluir_de_consulta( $args );
	}

	/** Oculta las fotos en la biblioteca AJAX a quien no puede moderar comentarios. */
	public function ocultar_en_biblioteca_publica( $args ) {
		if ( current_user_can( 'moderate_comments' ) ) {
			return $args;
		}
		return self::excluir_de_consulta( $args );
	}

	/**
	 * Elimina la foto justo antes de borrar definitivamente la reseña.
	 *
	 * @param int             $comment_id Comentario que se va a borrar.
	 * @param WP_Comment|null $comentario Objeto entregado por WordPress.
	 */
	public function eliminar_al_borrar( $comment_id, $comentario = null ) {
		unset( $comentario );
		self::eliminar_fichero( (int) $comment_id );
	}

	/**
	 * Borra tanto el adjunto público como el vínculo desde la reseña.
	 *
	 * @param int $comment_id Comentario dueño de la foto.
	 */
	protected static function eliminar_fichero( $comment_id ) {
		$adjunto = self::de( $comment_id );
		if ( $adjunto <= 0 ) {
			return;
		}
		wp_delete_attachment( $adjunto, true );
		delete_comment_meta( $comment_id, self::META );
	}

	/**
	 * Pinta la foto debajo de la reseña.
	 */
	public function pintar() {
		$comentario = get_comment();
		if ( ! $comentario ) {
			return;
		}
		$adjunto = self::de( $comentario->comment_ID );
		if ( $adjunto <= 0 ) {
			return;
		}
		// Si la reseña está pendiente de aprobación, su foto tampoco se enseña. WordPress ya
		// esconde el texto; la foto tiene que ir con él.
		if ( '1' !== (string) $comentario->comment_approved ) {
			return;
		}

		$url = wp_get_attachment_image_url( $adjunto, 'medium' );
		if ( ! $url ) {
			return;
		}

		printf(
			'<p class="vopi-foto" style="margin:8px 0 0;"><img src="%s" alt="%s" '
			. 'loading="lazy" style="max-width:220px;height:auto;border-radius:8px;"></p>',
			esc_url( $url ),
			esc_attr__( 'Foto enviada por el cliente con su opinión', 'veltrio-verified-reviews-for-woocommerce' )
		);
	}
}
