<?php
/**
 * NUCLEO - quitarle a un JPEG los metadatos, y con ellos las coordenadas GPS.
 *
 * POR QUE EXISTE, Y POR QUE A NIVEL DE BYTES
 *
 * 18-ago-2026. Una foto hecha con el movil lleva dentro las coordenadas de donde se tomo. Si
 * el cliente fotografia el producto en su casa y la tienda publica ese fichero, esta
 * publicando la direccion de su cliente sin saberlo. Ninguna tienda pequeña sabe que esto
 * pasa, y por eso el plugin tiene que hacerlo por ella.
 *
 * Lo que habia no lo hacia: `limpiar_localizacion()` vaciaba los campos del array de
 * metadatos de WordPress -o sea, de la BASE DE DATOS- y el JPEG de `uploads/` conservaba su
 * EXIF intacto. Lo unico que lo borraba de verdad era recodificar la imagen, y eso solo
 * pasaba si la foto superaba los 1600 px: una foto de movil ya reducida se publicaba con las
 * coordenadas dentro.
 *
 * 🔑 SE HACE CON LOS BYTES Y NO CON `gd` NI `exif` A PROPOSITO. Las dos son extensiones que
 * el hosting puede no tener -este mismo PC no las tiene- y una barrera de proteccion de
 * datos no puede depender de una extension opcional. Recorrer los marcadores de un JPEG es
 * PHP puro, funciona en cualquier sitio y ademas se puede portar tal cual a PrestaShop.
 *
 * QUE HACE. Un JPEG es una lista de segmentos: cada uno empieza por 0xFF, un byte de
 * marcador y su longitud. Los metadatos viven en los segmentos APP1 (EXIF, y tambien XMP) y
 * APP13 (IPTC). Se copian todos los segmentos MENOS esos, y los datos de imagen no se tocan:
 * la foto se ve exactamente igual, pesa un poco menos y ya no dice donde se hizo.
 *
 * 23-sep-2026 (revision Codex de la 0.18.3): tambien PNG y WEBP, que el plugin acepta. Antes
 * `tiene_metadatos()` decia «no» para cualquier formato que no fuera JPEG, asi que un WEBP de
 * movil con su EXIF se publicaba tal cual. PNG: se quitan los bloques eXIf, tEXt, zTXt e iTXt
 * (EXIF y XMP viajan ahi). WEBP (RIFF): se quitan los bloques EXIF y XMP, se corrige el tamaño
 * del RIFF y se apagan sus banderas en VP8X. Un PNG o WEBP que no se sabe leer se da por
 * CON metadatos: el que llama rechaza la foto en vez de publicarla a ciegas.
 *
 * @package Veltrio\Opina\Nucleo
 */

namespace Veltrio\Opina\Nucleo; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Veltrio\Opina es el prefijo único de proveedor y producto, con más de cuatro letras.

class Exif {

	/** Segmentos que se tiran: APP1 (EXIF y XMP) y APP13 (IPTC). */
	const FUERA = array( "\xE1", "\xED" );

	/** Bloques de un PNG que llevan metadatos (EXIF, XMP, texto libre). */
	const PNG_FUERA = array( 'eXIf', 'tEXt', 'zTXt', 'iTXt' );

	/** Bloques de un WEBP que llevan metadatos. */
	const WEBP_FUERA = array( 'EXIF', 'XMP ' );

	/** @param string $bytes */
	public static function es_png( $bytes ) {
		return strlen( $bytes ) > 8 && "\x89PNG\r\n\x1a\n" === substr( $bytes, 0, 8 );
	}

	/** @param string $bytes */
	public static function es_webp( $bytes ) {
		return strlen( $bytes ) > 12 && 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 );
	}

	/**
	 * Bloques de un PNG: lista de [tipo, inicio, longitud total], o null si no se sabe leer.
	 *
	 * @param string $bytes
	 * @return array<int,array{0:string,1:int,2:int}>|null
	 */
	private static function bloques_png( $bytes ) {
		$len = strlen( $bytes );
		$i   = 8;
		$out = array();
		while ( $i + 12 <= $len ) {
			$tam  = unpack( 'N', substr( $bytes, $i, 4 ) );
			$tam  = (int) $tam[1];
			$tipo = substr( $bytes, $i + 4, 4 );
			$tot  = 12 + $tam;
			if ( $tam < 0 || $i + $tot > $len ) {
				return null;
			}
			$out[] = array( $tipo, $i, $tot );
			$i    += $tot;
			if ( 'IEND' === $tipo ) {
				return $out;
			}
		}
		return null; // sin IEND: no se sabe leer entero
	}

	/**
	 * Bloques de un WEBP (despues de la cabecera de 12 bytes): lista de [tipo, inicio, longitud
	 * total con relleno], o null si no se sabe leer.
	 *
	 * @param string $bytes
	 * @return array<int,array{0:string,1:int,2:int}>|null
	 */
	private static function bloques_webp( $bytes ) {
		$len = strlen( $bytes );
		$i   = 12;
		$out = array();
		while ( $i + 8 <= $len ) {
			$tipo = substr( $bytes, $i, 4 );
			$tam  = unpack( 'V', substr( $bytes, $i + 4, 4 ) );
			$tam  = (int) $tam[1];
			$tot  = 8 + $tam + ( $tam % 2 );
			if ( $tam < 0 || $i + 8 + $tam > $len ) {
				return null;
			}
			$out[] = array( $tipo, $i, min( $tot, $len - $i ) );
			$i    += $tot;
		}
		return $i >= $len ? $out : null;
	}

	/**
	 * ¿Este contenido parece un JPEG?
	 *
	 * @param string $bytes Contenido del fichero.
	 * @return bool
	 */
	public static function es_jpeg( $bytes ) {
		return strlen( $bytes ) > 3 && "\xFF\xD8" === substr( $bytes, 0, 2 );
	}

	/**
	 * ¿Lleva metadatos EXIF dentro?
	 *
	 * Sirve para comprobarlo desde fuera sin la extension `exif`, que es justo lo que hacia
	 * falta para poder PROBAR que se han quitado.
	 *
	 * @param string $bytes Contenido del fichero.
	 * @return bool
	 */
	public static function tiene_metadatos( $bytes ) {
		if ( self::es_png( $bytes ) ) {
			$bloques = self::bloques_png( $bytes );
			if ( null === $bloques ) {
				return true; // no se sabe leer: se da por CON metadatos
			}
			foreach ( $bloques as $b ) {
				if ( in_array( $b[0], self::PNG_FUERA, true ) ) {
					return true;
				}
			}
			// Tercera revisión (23-sep-2026, H2): lo que va DETRÁS de IEND tampoco es imagen y
			// puede llevar cualquier cosa. Cuenta como metadatos; `quitar()` lo recorta.
			$ultimo = end( $bloques );
			return ( $ultimo[1] + $ultimo[2] ) < strlen( $bytes );
		}
		if ( self::es_webp( $bytes ) ) {
			$bloques = self::bloques_webp( $bytes );
			if ( null === $bloques ) {
				return true;
			}
			foreach ( $bloques as $b ) {
				if ( in_array( $b[0], self::WEBP_FUERA, true ) ) {
					return true;
				}
			}
			return false;
		}
		if ( ! self::es_jpeg( $bytes ) ) {
			return false;
		}

		$i   = 2;
		$len = strlen( $bytes );

		while ( $i + 4 <= $len && "\xFF" === $bytes[ $i ] ) {
			$marcador = $bytes[ $i + 1 ];

			// A partir del inicio de datos (SOS) ya no hay mas cabeceras que mirar.
			if ( "\xDA" === $marcador ) {
				return false;
			}
			if ( in_array( $marcador, self::FUERA, true ) ) {
				return true;
			}

			$tam = ( ord( $bytes[ $i + 2 ] ) << 8 ) + ord( $bytes[ $i + 3 ] );
			if ( $tam < 2 ) {
				return false;   // Longitud imposible: fichero corrupto, no se toca.
			}
			$i += 2 + $tam;
		}

		return false;
	}

	/**
	 * Devuelve el mismo JPEG sin los segmentos de metadatos.
	 *
	 * Si no es un JPEG, o si viene corrupto, **se devuelve tal cual**: mejor una foto con
	 * metadatos que una foto rota. El que llama tiene que saber si se limpio, y para eso
	 * esta `tiene_metadatos()`.
	 *
	 * @param string $bytes Contenido del fichero.
	 * @return string
	 */
	public static function quitar( $bytes ) {
		if ( self::es_png( $bytes ) ) {
			$bloques = self::bloques_png( $bytes );
			if ( null === $bloques ) {
				return $bytes;
			}
			$out = substr( $bytes, 0, 8 );
			foreach ( $bloques as $b ) {
				if ( ! in_array( $b[0], self::PNG_FUERA, true ) ) {
					$out .= substr( $bytes, $b[1], $b[2] );
				}
			}
			return $out;
		}
		if ( self::es_webp( $bytes ) ) {
			$bloques = self::bloques_webp( $bytes );
			if ( null === $bloques ) {
				return $bytes;
			}
			$cuerpo = '';
			foreach ( $bloques as $b ) {
				if ( in_array( $b[0], self::WEBP_FUERA, true ) ) {
					continue;
				}
				$trozo = substr( $bytes, $b[1], $b[2] );
				if ( 'VP8X' === $b[0] && strlen( $trozo ) > 8 ) {
					// Banderas de VP8X: bit 3 = EXIF, bit 2 = XMP. Ya no estan: se apagan.
					$trozo[8] = chr( ord( $trozo[8] ) & ~0x0C );
				}
				$cuerpo .= $trozo;
			}
			return 'RIFF' . pack( 'V', 4 + strlen( $cuerpo ) ) . 'WEBP' . $cuerpo;
		}
		if ( ! self::es_jpeg( $bytes ) ) {
			return $bytes;
		}

		$out = "\xFF\xD8";
		$i   = 2;
		$len = strlen( $bytes );

		while ( $i + 4 <= $len && "\xFF" === $bytes[ $i ] ) {
			$marcador = $bytes[ $i + 1 ];

			// Desde SOS hasta el final va la imagen comprimida: se copia entera y se acabo.
			if ( "\xDA" === $marcador ) {
				return $out . substr( $bytes, $i );
			}

			$tam = ( ord( $bytes[ $i + 2 ] ) << 8 ) + ord( $bytes[ $i + 3 ] );
			if ( $tam < 2 || $i + 2 + $tam > $len ) {
				return $bytes;   // Algo no cuadra: se devuelve el original sin tocar.
			}

			if ( ! in_array( $marcador, self::FUERA, true ) ) {
				$out .= substr( $bytes, $i, 2 + $tam );
			}

			$i += 2 + $tam;
		}

		// Sin SOS no es un JPEG que sepamos leer del todo: no se arriesga.
		return $bytes;
	}
}
