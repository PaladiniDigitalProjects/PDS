<?php
/**
 * Plugin Name:       PDS Estat dels agents
 * Description:       Estado de los agentes del Mac mini de PDS en el administrador. El mini envía un JSON por REST (con su contraseña de aplicación) y aquí solo lo ven los administradores. No hay ninguna lectura pública.
 * Version:           1.19.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Paladini Digital Solutions
 * License:           GPL-2.0-or-later
 * Text Domain:       pds-estat-agents
 */

defined( 'ABSPATH' ) || exit;

const PDSEA_OPTION     = 'pds_estat_agents';
const PDSEA_CAP        = 'manage_options';
const PDSEA_MAX_AGENTS = 30;
// Si el último envío tiene más de estas horas, el mini (o el script) ha dejado de informar.
const PDSEA_STALE_H    = 26;
const PDSEA_HIST       = 'pds_estat_agents_hist';
const PDSEA_HIST_DIAS  = 7;

/**
 * Escritura: POST /wp-json/pds-estat-agents/v1/estat. Solo administradores
 * (el mini se autentica con una contraseña de aplicación). No hay ruta GET.
 */
add_action( 'rest_api_init', function () {
	register_rest_route( 'pds-estat-agents/v1', '/estat', array(
		'methods'             => 'POST',
		'callback'            => 'pdsea_rest_guardar',
		'permission_callback' => function () {
			return current_user_can( PDSEA_CAP );
		},
	) );
} );

function pdsea_texto( $v, $max ) {
	$v = is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
	return mb_substr( $v, 0, $max );
}

/** URL https de un dominio concreto, o vacía. */
function pdsea_url( $url, $patron_host ) {
	$url  = esc_url_raw( (string) $url, array( 'https' ) );
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	return preg_match( $patron_host, $host ) ? $url : '';
}

/** Serie [{d: 'Y-m-d', n: número}] saneada. */
function pdsea_serie( $v, $max = 120 ) {
	$out = array();
	foreach ( array_slice( (array) $v, -$max ) as $p ) {
		if ( is_array( $p ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $p['d'] ?? '' ) ) && is_numeric( $p['n'] ?? null ) ) {
			$out[] = array( 'd' => $p['d'], 'n' => 0 + $p['n'] );
		}
	}
	return $out;
}

/** Gráfico de línea en SVG (sin librerías). $xs = versión mini, sin ejes. */
function pdsea_linea( $serie, $w, $h, $xs = false ) {
	if ( count( $serie ) < 1 ) {
		return '';
	}
	$vals = wp_list_pluck( $serie, 'n' );
	$min  = $xs ? min( $vals ) : 0;
	$max  = max( $vals );
	$rng  = max( 1, $max - $min );
	$n    = count( $serie );
	$pad  = $xs ? 2 : 4;
	$pts  = array();
	foreach ( $serie as $i => $p ) {
		$x     = 1 === $n ? $w / 2 : $pad + ( $w - 2 * $pad ) * $i / ( $n - 1 );
		$y     = $h - $pad - ( $h - 2 * $pad ) * ( $p['n'] - $min ) / $rng;
		$pts[] = round( $x, 1 ) . ',' . round( $y, 1 );
	}
	$tit = $serie[0]['d'] . ' → ' . $serie[ $n - 1 ]['d'];
	$svg = sprintf( '<svg class="pdsea-linea%s" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" aria-label="%s"><title>%s</title>', $xs ? ' is-xs' : '', $w, $h, esc_attr( $tit ), esc_html( $tit ) );
	if ( 1 === $n ) {
		$xy   = explode( ',', $pts[0] );
		$svg .= sprintf( '<circle cx="%s" cy="%s" r="2" />', $xy[0], $xy[1] );
	} else {
		if ( ! $xs ) {
			$svg .= sprintf( '<polygon class="area" points="%s %s,%d %s,%d" />', implode( ' ', $pts ), explode( ',', end( $pts ) )[0], $h, explode( ',', $pts[0] )[0], $h );
		}
		$svg .= sprintf( '<polyline points="%s" />', implode( ' ', $pts ) );
	}
	return $svg . '</svg>';
}

function pdsea_semana( $sem ) {
	$out = array();
	foreach ( array_slice( (array) $sem, 0, 7 ) as $d ) {
		if ( is_array( $d ) && ! empty( $d['fecha'] ) ) {
			$out[] = array(
				'fecha'  => pdsea_texto( $d['fecha'], 10 ),
				'dia'    => pdsea_texto( $d['dia'] ?? '', 4 ),
				'estado' => in_array( $d['estado'] ?? '', array( 'ok', 'fail', 'prox', 'nada' ), true ) ? $d['estado'] : 'nada',
			);
		}
	}
	return $out;
}

/** Cifra con los nuevos: «198 (+5)», verde si sube y rojo si baja. */
function pdsea_cifra( $etiqueta, $c, $titulo_sin = '' ) {
	$d   = $c['delta'];
	$tit = $c['desde'] ? 'Nuevos desde el ' . wp_date( 'd/m/Y', strtotime( $c['desde'] . ' 12:00' ) ) : $titulo_sin;
	if ( null === $d ) {
		// Aún no hay histórico con el que comparar: +0, en gris, hasta que lo haya
		$d   = 0;
		$tit = $titulo_sin ? $titulo_sin : 'Se cuenta desde que hay histórico';
	}
	$em  = sprintf( '<em class="%s">(%s)</em>', $d > 0 ? 'is-up' : ( $d < 0 ? 'is-down' : '' ), esc_html( ( $d > 0 ? '+' : '' ) . $d ) );
	return sprintf( '<div class="pdsea-seg" title="%s"><span>%s</span><b>%s</b>%s</div>', esc_attr( $tit ), esc_html( $etiqueta ), esc_html( number_format_i18n( $c['total'] ) ), $em );
}

/** Franja de la semana (lunes-domingo). */
function pdsea_franja( $semana ) {
	$mapa = array( 'ok' => 'ok', 'fail' => 'fail', 'prox' => 'prox', 'nada' => 'line' );
	$hoy  = wp_date( 'Y-m-d' );
	$html = '<div class="pdsea-hist" title="Esta semana: verde, hecho · rojo, falló o no corrió · naranja, pendiente · gris, no toca">';
	foreach ( $semana as $d ) {
		$html .= sprintf(
			'<div class="pdsea-dia%s" style="--c:var(--%s)"><i></i>%s</div>',
			$hoy === $d['fecha'] ? ' is-hoy' : '',
			esc_attr( $mapa[ $d['estado'] ] ),
			esc_html( mb_strtoupper( mb_substr( $d['dia'], 0, 1 ) ) )
		);
	}
	return $html . '</div>';
}

/** Detalle opcional por agente: pasadas con sus titulares (cadena) y máquinas (vault). */
function pdsea_extra( $x ) {
	$out = array();
	if ( ! is_array( $x ) ) {
		return $out;
	}
	foreach ( array_slice( (array) ( $x['pasadas'] ?? array() ), 0, 8 ) as $p ) {
		if ( ! is_array( $p ) || empty( $p['fecha'] ) ) {
			continue;
		}
		$tits = array();
		foreach ( array_slice( (array) ( $p['titulares'] ?? array() ), 0, 8 ) as $t ) {
			if ( is_array( $t ) && ! empty( $t['titulo'] ) ) {
				$url    = esc_url_raw( (string) ( $t['url'] ?? '' ), array( 'https' ) );
				$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
				$tits[] = array(
					'titulo' => pdsea_texto( $t['titulo'], 140 ),
					'estado' => 'rechazado' === ( $t['estado'] ?? '' ) ? 'rechazado' : 'escrito',
					// Solo enlaces a Notion.
					'url'    => preg_match( '/(^|\.)notion\.(so|com)$/', $host ) ? $url : '',
				);
			}
		}
		$out['pasadas'][] = array(
			'fecha'     => pdsea_texto( $p['fecha'], 10 ),
			'dia'       => pdsea_texto( $p['dia'] ?? '', 4 ),
			'ok'        => ! empty( $p['ok'] ),
			'detalle'   => pdsea_texto( $p['detalle'] ?? '', 60 ),
			'titulares' => $tits,
		);
	}
	foreach ( array_slice( (array) ( $x['redes'] ?? array() ), 0, 6 ) as $r ) {
		if ( is_array( $r ) && ! empty( $r['nombre'] ) ) {
			$out['redes'][] = array(
				'nombre' => pdsea_texto( $r['nombre'], 30 ),
				'total'  => is_numeric( $r['total'] ?? null ) ? (int) $r['total'] : null,
				'delta'  => is_numeric( $r['delta'] ?? null ) ? (int) $r['delta'] : null,
				'desde'  => pdsea_texto( $r['desde'] ?? '', 10 ),
				'nota'   => pdsea_texto( $r['nota'] ?? '', 60 ),
				'serie'  => pdsea_serie( $r['serie'] ?? array(), 120 ),
			);
		}
	}
	if ( ! empty( $x['contactos'] ) && is_array( $x['contactos'] ) ) {
		foreach ( array( 'crm', 'mailchimp' ) as $k ) {
			$c = $x['contactos'][ $k ] ?? null;
			if ( is_array( $c ) && is_numeric( $c['total'] ?? null ) ) {
				$out['contactos'][ $k ] = array(
					'total' => (int) $c['total'],
					'delta' => is_numeric( $c['delta'] ?? null ) ? (int) $c['delta'] : null,
					'desde' => pdsea_texto( $c['desde'] ?? '', 10 ),
					'bajas'     => is_numeric( $c['bajas'] ?? null ) ? (int) $c['bajas'] : null,
					'rebotados' => is_numeric( $c['rebotados'] ?? null ) ? (int) $c['rebotados'] : null,
				);
			}
		}
	}
	if ( ! empty( $x['semana'] ) ) {
		$out['semana'] = pdsea_semana( $x['semana'] );
	}
	foreach ( array_slice( (array) ( $x['controles'] ?? array() ), 0, 4 ) as $c ) {
		if ( is_array( $c ) && ! empty( $c['nombre'] ) ) {
			$out['controles'][] = array(
				'nombre' => pdsea_texto( $c['nombre'], 60 ),
				'semana' => pdsea_semana( $c['semana'] ?? array() ),
			);
		}
	}
	if ( ! empty( $x['haiku'] ) && is_string( $x['haiku'] ) ) {
		$out['haiku'] = mb_substr( sanitize_textarea_field( $x['haiku'] ), 0, 400 );
	}
	if ( ! empty( $x['tema'] ) && is_array( $x['tema'] ) ) {
		$out['tema'] = array(
			'titulo'  => pdsea_texto( $x['tema']['titulo'] ?? '', 160 ),
			'notas'   => pdsea_texto( $x['tema']['notas'] ?? '', 400 ),
			'ambitos' => pdsea_texto( $x['tema']['ambitos'] ?? '', 200 ),
			'url'     => pdsea_url( $x['tema']['url'] ?? '', '/(^|\.)notion\.(so|com)$/' ),
			'seg'     => null,
		);
		$sg = $x['tema']['seguidores'] ?? null;
		if ( is_array( $sg ) && is_numeric( $sg['total'] ?? null ) ) {
			$out['tema']['seg'] = array(
				'total' => (int) $sg['total'],
				'delta' => is_numeric( $sg['delta'] ?? null ) ? (int) $sg['delta'] : null,
				'desde' => pdsea_texto( $sg['desde'] ?? '', 10 ),
			);
		}
	}
	if ( ! empty( $x['linkedin'] ) && is_array( $x['linkedin'] ) ) {
		$l   = $x['linkedin'];
		$num = function ( $v ) { return is_numeric( $v ) ? 0 + $v : null; };
		$li  = array();
		foreach ( array( 'impresiones', 'unicas', 'clics', 'reacciones', 'comentarios', 'compartidos', 'engagement', 'seguidores' ) as $k ) {
			$li[ $k ] = $num( $l[ $k ] ?? null );
		}
		$li['periodo'] = null;
		if ( ! empty( $l['periodo'] ) && is_array( $l['periodo'] ) ) {
			$pe = array(
				'desde' => pdsea_texto( $l['periodo']['desde'] ?? '', 10 ),
				'hasta' => pdsea_texto( $l['periodo']['hasta'] ?? '', 10 ),
			);
			foreach ( array( 'impresiones', 'clics', 'reacciones', 'comentarios', 'compartidos' ) as $k ) {
				$pe[ $k ]           = (int) ( $l['periodo'][ $k ] ?? 0 );
				$pe[ $k . '_antes' ] = (int) ( $l['periodo'][ $k . '_antes' ] ?? 0 );
				$pe[ $k . '_pct' ]   = $num( $l['periodo'][ $k . '_pct' ] ?? null );
			}
			$li['periodo'] = $pe;
		}
		$li['dias']  = pdsea_serie( $l['dias'] ?? array(), 90 );
		$li['meses'] = array();
		foreach ( array_slice( (array) ( $l['meses'] ?? array() ), 0, 12 ) as $m ) {
			if ( is_array( $m ) && preg_match( '/^\d{4}-\d{2}$/', (string) ( $m['mes'] ?? '' ) ) ) {
				$li['meses'][] = array( 'mes' => $m['mes'], 'impresiones' => (int) ( $m['impresiones'] ?? 0 ), 'clics' => (int) ( $m['clics'] ?? 0 ), 'reacciones' => (int) ( $m['reacciones'] ?? 0 ) );
			}
		}
		$li['posts'] = array();
		foreach ( array_slice( (array) ( $l['posts'] ?? array() ), 0, 8 ) as $p ) {
			if ( is_array( $p ) ) {
				$li['posts'][] = array(
					'texto'       => pdsea_texto( $p['texto'] ?? '', 140 ),
					'fecha'       => pdsea_texto( $p['fecha'] ?? '', 10 ),
					'url'         => pdsea_url( $p['url'] ?? '', '/(^|\.)linkedin\.com$/' ),
					'impresiones' => $num( $p['impresiones'] ?? null ),
					'clics'       => $num( $p['clics'] ?? null ),
					'reacciones'  => $num( $p['reacciones'] ?? null ),
				);
			}
		}
		$out['linkedin'] = $li;
	}
	if ( ! empty( $x['proyectos'] ) && is_array( $x['proyectos'] ) ) {
		$pr  = $x['proyectos'];
		$top = array();
		foreach ( array_slice( (array) ( $pr['top'] ?? array() ), 0, 8 ) as $t ) {
			if ( is_array( $t ) && ! empty( $t['nombre'] ) ) {
				$top[] = array( 'nombre' => pdsea_texto( $t['nombre'], 60 ), 'cambios' => (int) ( $t['cambios'] ?? 0 ) );
			}
		}
		$out['proyectos'] = array( 'total' => (int) ( $pr['total'] ?? 0 ), 'activos' => (int) ( $pr['activos_30d'] ?? 0 ), 'top' => $top );
	}
	foreach ( array_slice( (array) ( $x['maquinas'] ?? array() ), 0, 6 ) as $m ) {
		if ( is_array( $m ) && ! empty( $m['nombre'] ) ) {
			$out['maquinas'][] = array(
				'nombre'  => pdsea_texto( $m['nombre'], 40 ),
				'ultima'  => pdsea_texto( $m['ultima'] ?? '', 16 ),
				'ok'      => ! empty( $m['ok'] ),
				'detalle' => pdsea_texto( $m['detalle'] ?? '', 60 ),
			);
		}
	}
	return $out;
}

function pdsea_rest_guardar( WP_REST_Request $req ) {
	$data = $req->get_json_params();
	if ( ! is_array( $data ) || ! isset( $data['agentes'] ) || ! is_array( $data['agentes'] ) ) {
		return new WP_Error( 'pdsea_formato', 'Se espera un JSON con «agentes».', array( 'status' => 400 ) );
	}

	$agentes = array();
	foreach ( array_slice( $data['agentes'], 0, PDSEA_MAX_AGENTS ) as $a ) {
		if ( ! is_array( $a ) || empty( $a['id'] ) ) {
			continue;
		}
		$estado = isset( $a['estado'] ) ? (string) $a['estado'] : '';
		if ( ! in_array( $estado, array( 'ok', 'fail', 'sin_datos' ), true ) ) {
			$estado = 'sin_datos';
		}
		$extra   = pdsea_extra( $a['extra'] ?? array() );
		$detalle = pdsea_texto( $a['detalle'] ?? '', 300 );
		$paradas = wp_list_pluck( wp_list_filter( $extra['maquinas'] ?? array(), array( 'ok' => false ) ), 'nombre' );
		if ( $paradas ) {
			$estado  = 'fail';
			$detalle = 'Sin sincronizar: ' . implode( ', ', $paradas ) . ' · ' . $detalle;
		}
		$agentes[] = array(
			'id'           => sanitize_key( $a['id'] ),
			'nombre'       => pdsea_texto( $a['nombre'] ?? $a['id'], 80 ),
			'programacion' => pdsea_texto( $a['programacion'] ?? '', 80 ),
			'estado'       => $estado,
			'ultima_marca' => pdsea_texto( $a['ultima_marca'] ?? '', 25 ),
			'detalle'      => $detalle,
			'extra'        => $extra,
		);
	}

	$generado = pdsea_texto( $data['generado_en'] ?? '', 25 );
	$ahora    = time();
	update_option( PDSEA_OPTION, array(
		'generado_en' => strtotime( $generado ) ? $generado : '',
		'recibido_en' => $ahora,
		'agentes'     => $agentes,
	), false );

	// Historial: solo id → estado por envío, 7 días como máximo.
	$hist   = get_option( PDSEA_HIST, array() );
	$hist   = is_array( $hist ) ? $hist : array();
	$hist[] = array( 't' => $ahora, 'e' => wp_list_pluck( $agentes, 'estado', 'id' ) );
	$limite = $ahora - PDSEA_HIST_DIAS * DAY_IN_SECONDS;
	$hist   = array_values( array_filter( $hist, function ( $h ) use ( $limite ) { return $h['t'] >= $limite; } ) );
	update_option( PDSEA_HIST, array_slice( $hist, -500 ), false );

	return array( 'ok' => true, 'agentes' => count( $agentes ) );
}

/** «hace …» en castellano, sin depender del idioma de la web (que es inglés). */
function pdsea_hace( $t ) {
	$m = max( 0, (int) round( ( time() - $t ) / 60 ) );
	if ( $m < 1 ) {
		return 'hace menos de un minuto';
	}
	if ( $m < 60 ) {
		return 'hace ' . $m . ( 1 === $m ? ' minuto' : ' minutos' );
	}
	$h = (int) floor( $m / 60 );
	if ( $h < 48 ) {
		return 'hace ' . $h . ( 1 === $h ? ' hora' : ' horas' );
	}
	return 'hace ' . (int) floor( $h / 24 ) . ' días';
}

/**
 * Peor estado de cada agente por día (fail > sin_datos > ok), últimos N días.
 * Devuelve [ 'Y-m-d' => [ id => estado ] ].
 */
function pdsea_historial_por_dia() {
	$hist = get_option( PDSEA_HIST, array() );
	$peso = array( 'ok' => 1, 'sin_datos' => 2, 'fail' => 3 );
	$dias = array();
	for ( $i = PDSEA_HIST_DIAS - 1; $i >= 0; $i-- ) {
		$dias[ wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS ) ] = array();
	}
	foreach ( (array) $hist as $h ) {
		$d = wp_date( 'Y-m-d', $h['t'] );
		if ( ! isset( $dias[ $d ] ) ) {
			continue;
		}
		foreach ( (array) $h['e'] as $id => $e ) {
			if ( ! isset( $dias[ $d ][ $id ] ) || $peso[ $e ] > $peso[ $dias[ $d ][ $id ] ] ) {
				$dias[ $d ][ $id ] = $e;
			}
		}
	}
	return $dias;
}

/**
 * Lectura: página «Agentes» del administrador, solo administradores.
 */
add_action( 'admin_menu', function () {
	add_menu_page( 'Estado de los agentes', 'Agentes', PDSEA_CAP, 'pds-estat-agents', 'pdsea_pagina', 'dashicons-heart', 81 );
} );

function pdsea_pagina() {
	if ( ! current_user_can( PDSEA_CAP ) ) {
		return;
	}
	$estat   = get_option( PDSEA_OPTION );
	$etiq    = array( 'ok' => 'OK', 'fail' => 'Falla', 'sin_datos' => 'Sin datos' );
	$colores = array( 'ok' => '#1a7f37', 'fail' => '#cf222e', 'sin_datos' => '#6e7781' );
	?>
	<div class="wrap">
		<h1>Estado de los agentes</h1>
		<?php if ( empty( $estat['agentes'] ) ) : ?>
			<p>Todavía no ha llegado ningún estado del Mac mini.</p>
		<?php else :
			$recibido = (int) $estat['recibido_en'];
			$horas    = ( time() - $recibido ) / HOUR_IN_SECONDS;
			$fallan   = count( array_filter( $estat['agentes'], function ( $a ) { return 'fail' === $a['estado']; } ) );
			?>
			<?php if ( $horas > PDSEA_STALE_H ) : ?>
				<div class="notice notice-error inline"><p><strong>El Mac mini no envía el estado desde hace <?php echo esc_html( (int) $horas ); ?> h.</strong> Los datos de abajo pueden estar desfasados.</p></div>
			<?php elseif ( $fallan ) : ?>
				<div class="notice notice-error inline"><p><strong><?php echo esc_html( $fallan ); ?> <?php echo 1 === $fallan ? 'proceso falla' : 'procesos fallan'; ?>.</strong></p></div>
			<?php else : ?>
				<div class="notice notice-success inline"><p>Todo en orden.</p></div>
			<?php endif; ?>
			<p>Último envío del mini: <?php echo esc_html( wp_date( 'd/m/Y H:i', $recibido ) ); ?> (<?php echo esc_html( pdsea_hace( $recibido ) ); ?>).</p>
			<table class="widefat striped" style="max-width:1100px">
				<thead><tr><th style="width:90px">Estado</th><th>Proceso</th><th>Programación</th><th>Última marca</th><th>Detalle (última línea del log)</th></tr></thead>
				<tbody>
				<?php foreach ( $estat['agentes'] as $a ) :
					$e = $a['estado'];
					?>
					<tr>
						<td><span style="display:inline-block;padding:2px 8px;border-radius:10px;color:#fff;background:<?php echo esc_attr( $colores[ $e ] ); ?>"><?php echo esc_html( $etiq[ $e ] ); ?></span></td>
						<td><strong><?php echo esc_html( $a['nombre'] ); ?></strong><br><code><?php echo esc_html( $a['id'] ); ?></code></td>
						<td><?php echo esc_html( $a['programacion'] ); ?></td>
						<td><?php echo esc_html( $a['ultima_marca'] ? $a['ultima_marca'] : '—' ); ?></td>
						<td style="font-family:monospace;font-size:12px;word-break:break-word"><?php echo esc_html( $a['detalle'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Dashboard para una página privada: [pds_estat_agents].
 * Solo pinta algo a administradores; a cualquier otro usuario, nada.
 */
add_shortcode( 'pds_estat_agents', 'pdsea_dashboard' );

// Chart.js 4.4.1, copia local (la página es privada: nada de CDN). Solo se carga si el shortcode lo pide.
add_action( 'wp_enqueue_scripts', function () {
	wp_register_script( 'pdsea-chart', plugins_url( 'assets/chart.umd.min.js', __FILE__ ), array(), '4.4.1', true );
	wp_add_inline_script( 'pdsea-chart', <<<'JS'
(function () {
	function pinta() {
		document.querySelectorAll('canvas[data-pdsea-chart]').forEach(function (c) {
			var d = JSON.parse(c.dataset.pdseaChart);
			var css = getComputedStyle(c.closest('.pdsea'));
			var azul = css.getPropertyValue('--brand').trim() || '#0000ff';
			var gris = css.getPropertyValue('--muted').trim() || '#5c6670';
			var linea = css.getPropertyValue('--line').trim() || '#e3e6ea';
			if (c._grafico) { c._grafico.destroy(); }
			c._grafico = new Chart(c, {
				type: 'line',
				data: {
					labels: d.etiquetas,
					datasets: [
						{ label: 'Impresiones', data: d.impresiones, borderColor: azul, backgroundColor: azul + '1a', fill: true, tension: 0.3, pointRadius: 3, yAxisID: 'y' },
						{ label: 'Clics', data: d.clics, borderColor: gris, borderDash: [4, 3], fill: false, tension: 0.3, pointRadius: 2, yAxisID: 'y2' }
					]
				},
				options: {
					maintainAspectRatio: false,
					interaction: { mode: 'index', intersect: false },
					plugins: { legend: { position: 'bottom', labels: { color: gris, boxWidth: 12, font: { family: 'IBM Plex Sans', size: 11 } } } },
					scales: {
						x: { grid: { display: false }, ticks: { color: gris, font: { size: 11 } } },
						y: { beginAtZero: true, grid: { color: linea }, ticks: { color: gris, font: { size: 11 } }, title: { display: true, text: 'Impresiones', color: gris } },
						y2: { beginAtZero: true, position: 'right', grid: { display: false }, ticks: { color: gris, font: { size: 11 } }, title: { display: true, text: 'Clics', color: gris } }
					}
				}
			});
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', pinta); } else { pinta(); }
	// Al cambiar entre modo claro y oscuro, se vuelve a pintar con los colores nuevos
	new MutationObserver(pinta).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
})();
JS
	);
} );

/** ¿La página actual lleva el dashboard? */
function pdsea_es_pagina() {
	return is_singular() && has_shortcode( (string) get_post_field( 'post_content', get_queried_object_id() ), 'pds_estat_agents' );
}

// Además de la cabecera: <meta name="robots" content="noindex, nofollow, noarchive"> en esa página.
add_filter( 'wp_robots', function ( $robots ) {
	if ( pdsea_es_pagina() ) {
		$robots['noindex']   = true;
		$robots['nofollow']  = true;
		$robots['noarchive'] = true;
		unset( $robots['index'], $robots['follow'], $robots['max-image-preview'] );
	}
	return $robots;
}, 999 );
// Yoast, si decide por su cuenta
add_filter( 'wpseo_robots', function ( $r ) { return pdsea_es_pagina() ? 'noindex, nofollow, noarchive' : $r; }, 999 );

// La página que lo lleva no se indexa ni se cachea.
add_action( 'template_redirect', function () {
	if ( is_singular() && has_shortcode( (string) get_post_field( 'post_content', get_queried_object_id() ), 'pds_estat_agents' ) ) {
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
	}
} );

function pdsea_dashboard() {
	if ( ! current_user_can( PDSEA_CAP ) ) {
		return '';
	}
	$estat = get_option( PDSEA_OPTION );
	if ( empty( $estat['agentes'] ) ) {
		return '<p>Todavía no ha llegado ningún estado del Mac mini.</p>';
	}

	$agentes  = $estat['agentes'];
	$recibido = (int) $estat['recibido_en'];
	$horas    = ( time() - $recibido ) / HOUR_IN_SECONDS;
	$cuenta   = array_count_values( wp_list_pluck( $agentes, 'estado' ) ) + array( 'ok' => 0, 'fail' => 0, 'sin_datos' => 0 );
	$etiq     = array( 'ok' => 'OK', 'fail' => 'Falla', 'sin_datos' => 'Sin datos' );
	$dias     = pdsea_historial_por_dia();
	$inicial  = array( 'L', 'M', 'X', 'J', 'V', 'S', 'D' );
	// La franja de 7 días solo en las tarjetas sin detalle propio (la cadena y el Cervell ya lo tienen).

	if ( $horas > PDSEA_STALE_H ) {
		$titular = 'El Mac mini no envía el estado desde hace ' . (int) $horas . ' h';
		$tono    = 'fail';
	} elseif ( $cuenta['fail'] ) {
		$titular = $cuenta['fail'] . ( 1 === $cuenta['fail'] ? ' proceso falla' : ' procesos fallan' );
		$tono    = 'fail';
	} else {
		$titular = 'Todo en orden';
		$tono    = 'ok';
	}

	ob_start();
	?>
	<style>
	.pdsea{--ok:#1a7f37;--fail:#cf222e;--prox:#e8890c;--nd:#8c959f;--fg:#111;--muted:#5c6670;--card:#fff;--line:#e3e6ea;--brand:#0000ff;font-family:"IBM Plex Sans",-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:var(--fg);max-width:1100px;margin:0 auto}
	html.pds-dark .pdsea{--ok:#3fb950;--fail:#ff6b6b;--prox:#f0a03c;--nd:#6e7781;--fg:#f2f2f2;--muted:#a3abb4;--card:#16181c;--line:#2c3036;--brand:#6b6bff}
	.pdsea-head{display:flex;flex-wrap:wrap;gap:16px;align-items:center;justify-content:space-between;padding:20px 24px;border-radius:12px;background:var(--card);margin-bottom:20px}
	.pdsea-head h2{margin:0;font-size:1.5rem;line-height:1.2}
	.pdsea-head p{margin:4px 0 0;color:var(--muted);font-size:.9rem}
	.pdsea-kpis{display:flex;gap:20px}
	.pdsea-kpi{text-align:center;min-width:64px}
	.pdsea-kpi b{display:block;font-size:1.75rem;line-height:1;font-weight:300}
	.pdsea-kpi span{font-size:.75rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
	.pdsea-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;align-items:stretch}
	@media (max-width:820px){.pdsea-grid{grid-template-columns:1fr}.pdsea-card.is-wide{grid-column:auto}.pdsea-card.is-tall{grid-row:auto}}
	.pdsea-card{background:var(--card);border:0;border-radius:12px;padding:18px 20px;display:flex;flex-direction:column;gap:10px;min-width:0}
	.pdsea-top{display:flex;justify-content:space-between;align-items:flex-start;gap:10px}
	.pdsea-card h3{margin:0;font-size:1.05rem;line-height:1.3}
	.pdsea-card small{color:var(--muted);font-size:.8rem}
	.pdsea-badge{flex:none;padding:3px 10px;border-radius:999px;color:#fff;font-size:.75rem;font-weight:600;background:var(--c)}
	.pdsea-meta{font-size:.85rem;color:var(--muted)}
	.pdsea-meta strong{color:var(--fg);font-weight:600}
	.pdsea-det{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.75rem;color:var(--muted);background:color-mix(in srgb,var(--line) 40%,transparent);border-radius:6px;padding:8px 10px;overflow-wrap:anywhere;max-height:5.2em;overflow:hidden}
	.pdsea-card.is-wide{grid-column:span 2}
	.pdsea-card.is-tall{grid-row:span 2}
	.pdsea-sub{font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);margin:4px 0 0}
	.pdsea-runs{display:flex;flex-wrap:wrap;gap:6px}
	.pdsea-tabs{display:flex;flex-wrap:wrap;gap:6px}
	.pdsea-tab{font:inherit;cursor:pointer;border:0}
	.pdsea-tab[aria-selected=true]{outline:2px solid var(--c);outline-offset:1px;font-weight:600}
	.pdsea-panel[hidden]{display:none}
	.pdsea-panel p{margin:0 0 6px;font-size:.8rem;color:var(--muted)}
	.pdsea-maq{margin:0;padding:0;list-style:none;display:flex;flex-direction:column;gap:6px}
	.pdsea-maq li{display:flex;justify-content:space-between;gap:8px;font-size:.85rem}
	.pdsea-maq li span{color:var(--muted)}
	.pdsea-run{display:flex;align-items:center;gap:6px;font-size:.8rem;padding:4px 10px;border-radius:999px;background:color-mix(in srgb,var(--c) 14%,transparent);color:var(--fg)}
	.pdsea-run:before{content:"";width:8px;height:8px;border-radius:50%;background:var(--c)}
	.pdsea-tits{margin:0;padding:0;list-style:none;display:flex;flex-direction:column;gap:6px}
	.pdsea-tits li{font-size:.9rem;line-height:1.35}
	.pdsea-tits a{color:var(--brand);text-decoration:none}
	.pdsea-tits a:hover{text-decoration:underline}
	.pdsea-tits em{font-style:normal;font-size:.7rem;margin-left:6px;padding:1px 7px;border-radius:999px;color:#fff;background:var(--fail)}
	.pdsea-hist{display:flex;gap:4px;align-items:flex-end}
	.pdsea-dia{flex:1;text-align:center;font-size:.65rem;color:var(--muted)}
	.pdsea-dia i{display:block;height:3px;border-radius:0;margin-bottom:3px;background:var(--c,var(--line))}
	.pdsea-dia.is-hoy{color:var(--fg);font-weight:600}
	.pdsea-haiku{margin:0;padding:4px 0 4px 14px;border-left:3px solid var(--brand);font-size:.95rem;line-height:1.5;font-style:italic}
.pdsea-tema{background:color-mix(in srgb,var(--brand) 7%,transparent);border-radius:10px;padding:12px 14px}
	.pdsea-tema h4{margin:2px 0 4px;font-size:1.1rem;line-height:1.3}
	.pdsea-tema h4 a{color:var(--brand);text-decoration:none}
	.pdsea-tema p{margin:0 0 4px;font-size:.85rem;color:var(--muted)}
	.pdsea-tema small{font-size:.75rem;color:var(--muted)}
.pdsea-seg{display:flex;align-items:baseline;gap:8px;margin-top:10px}
	.pdsea-seg span{font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);flex:1}
	.pdsea-seg b{font-size:1.5rem;line-height:1;font-weight:300}
	.pdsea-seg em{font-style:normal;font-weight:400;font-size:.95rem;color:var(--muted)}
	.pdsea-seg em.is-up{color:var(--ok)}
	.pdsea-seg em.is-down{color:var(--fail)}
.pdsea-contactos .pdsea-seg{margin-top:0}
	.pdsea-contactos small{font-size:.7rem;color:var(--muted)}
.pdsea-linea{display:block;width:100%;height:90px;overflow:visible}
	.pdsea-linea polyline{fill:none;stroke:var(--brand);stroke-width:1.5;vector-effect:non-scaling-stroke}
	.pdsea-linea .area{fill:color-mix(in srgb,var(--brand) 10%,transparent);stroke:none}
	.pdsea-linea circle{fill:var(--brand)}
	.pdsea-linea.is-xs{width:70px;height:22px;flex:none;align-self:center}
.pdsea-chart{position:relative;height:240px}
.pdsea-proy ul{margin:4px 0 0;padding:0;list-style:none;display:flex;flex-direction:column;gap:5px}
	.pdsea-proy li{display:grid;grid-template-columns:130px 1fr 34px;align-items:center;gap:8px;font-size:.85rem}
	.pdsea-proy li span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
	.pdsea-proy li i{display:block;height:6px;background:var(--brand);border-radius:0}
	.pdsea-proy li small{text-align:right;color:var(--muted);font-size:.75rem}
	.pdsea-li-kpis{display:flex;flex-wrap:wrap;gap:20px}
	.pdsea-li-kpis div{min-width:70px}
	.pdsea-li-kpis b{display:block;font-size:1.4rem;line-height:1.1}
	.pdsea-li-kpis span{font-size:.7rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.pdsea-delta{display:inline-block;font-size:.75rem;font-weight:600;margin-left:4px}
	.pdsea-delta.is-up{color:var(--ok)}
	.pdsea-delta.is-down{color:var(--fail)}
	.pdsea-li-kpis b{display:inline-block}
	.pdsea-li-kpis span{display:block}
	.pdsea-bars{display:flex;gap:10px;align-items:flex-end;height:110px}
	.pdsea-bar{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;gap:3px;font-size:.7rem;color:var(--muted)}
	.pdsea-bar i{display:block;width:100%;max-width:46px;background:var(--brand)}
	.pdsea-bar em{font-style:normal;color:var(--fg)}
	.pdsea-posts{margin:0;padding:0;list-style:none;display:flex;flex-direction:column;gap:6px}
	.pdsea-posts li{display:grid;grid-template-columns:44px 1fr auto;gap:10px;font-size:.85rem;line-height:1.35;align-items:baseline}
	.pdsea-posts a{color:var(--brand);text-decoration:none}
	.pdsea-post-f,.pdsea-post-n{color:var(--muted);font-size:.75rem;white-space:nowrap}
/* En esta página interna sobran el formulario de contacto del pie y el chat */
	#PDS_contactUs,.pdswt-fab,.pdswt-float,.pdswt-float-panel,.pdswt-chat--floating{display:none!important}
	.pdsea-foot{margin-top:16px;font-size:.8rem;color:var(--muted)}
	</style>
	<div class="pdsea">
		<div class="pdsea-head" style="--tono:var(--<?php echo esc_attr( $tono ); ?>)">
			<div>
				<h2><?php echo esc_html( $titular ); ?></h2>
				<p>Último envío del Mac mini: <?php echo esc_html( wp_date( 'd/m/Y H:i', $recibido ) ); ?> · <?php echo esc_html( pdsea_hace( $recibido ) ); ?></p>
			</div>
			<div class="pdsea-kpis">
				<div class="pdsea-kpi" style="color:var(--ok)"><b><?php echo (int) $cuenta['ok']; ?></b><span>OK</span></div>
				<div class="pdsea-kpi" style="color:var(--fail)"><b><?php echo (int) $cuenta['fail']; ?></b><span>Fallan</span></div>
				<div class="pdsea-kpi" style="color:var(--nd)"><b><?php echo (int) $cuenta['sin_datos']; ?></b><span>Sin datos</span></div>
			</div>
		</div>
		<div class="pdsea-grid">
		<?php foreach ( $agentes as $a ) :
			$c = 'sin_datos' === $a['estado'] ? 'nd' : $a['estado'];
			?>
			<div class="pdsea-card<?php echo empty( $a['extra']['pasadas'] ) && empty( $a['extra']['maquinas'] ) && empty( $a['extra']['linkedin'] ) ? '' : ' is-wide'; echo empty( $a['extra']['linkedin'] ) ? '' : ' is-tall'; ?>">
				<div class="pdsea-top">
					<div><h3><?php echo esc_html( $a['nombre'] ); ?></h3><small><?php echo esc_html( $a['programacion'] ); ?></small></div>
					<span class="pdsea-badge" style="--c:var(--<?php echo esc_attr( $c ); ?>)"><?php echo esc_html( $etiq[ $a['estado'] ] ); ?></span>
				</div>
				<?php if ( ! empty( $a['extra']['redes'] ) ) : ?>
					<div class="pdsea-contactos">
					<?php foreach ( $a['extra']['redes'] as $r ) :
						if ( null !== $r['total'] ) {
							echo str_replace( '<b>', pdsea_linea( $r['serie'], 70, 22, true ) . '<b>', pdsea_cifra( $r['nombre'], $r, 'Se cuenta desde el 27/11/2026, cuando empezó el histórico' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapado dentro
						} else {
							printf( '<div class="pdsea-seg"><span>%s</span><em>%s</em></div>', esc_html( $r['nombre'] ), esc_html( $r['nota'] ? $r['nota'] : 'Sin datos' ) );
						}
					endforeach; ?>
					<small>Entre paréntesis, los nuevos de los últimos 30 días.</small>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $a['extra']['contactos'] ) ) : ?>
					<div class="pdsea-contactos">
					<?php if ( ! empty( $a['extra']['contactos']['crm'] ) ) { echo pdsea_cifra( 'Contactos en el CRM', $a['extra']['contactos']['crm'] ); } // phpcs:ignore WordPress.Security.EscapeOutput -- escapado dentro ?>
					<?php if ( ! empty( $a['extra']['contactos']['mailchimp'] ) ) { echo pdsea_cifra( 'Suscriptores en Mailchimp', $a['extra']['contactos']['mailchimp'] ); } // phpcs:ignore WordPress.Security.EscapeOutput -- escapado dentro ?>
					<?php $mc = $a['extra']['contactos']['mailchimp'] ?? array(); ?>
					<?php if ( isset( $mc['bajas'], $mc['rebotados'] ) ) : ?>
						<small><?php echo esc_html( sprintf( 'No reciben la newsletter: %d bajas y %d rebotados.', $mc['bajas'], $mc['rebotados'] ) ); ?></small>
					<?php endif; ?>
					<small>Entre paréntesis, los nuevos de los últimos 30 días.</small>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $a['extra']['controles'] ) ) : ?>
					<?php foreach ( $a['extra']['controles'] as $c ) : ?>
						<p class="pdsea-sub"><?php echo esc_html( $c['nombre'] ); ?></p>
						<?php echo pdsea_franja( $c['semana'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapado dentro ?>
					<?php endforeach; ?>
				<?php elseif ( ! empty( $a['extra']['semana'] ) ) : ?>
				<?php echo pdsea_franja( $a['extra']['semana'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapado dentro ?>
				<?php elseif ( empty( $a['extra'] ) ) : ?>
				<div class="pdsea-hist" title="Últimos <?php echo (int) PDSEA_HIST_DIAS; ?> días (peor estado del día; gris si no llegó nada)">
				<?php foreach ( $dias as $d => $estados ) :
					$e  = $estados[ $a['id'] ] ?? '';
					$cv = '' === $e ? '' : '--c:var(--' . ( 'sin_datos' === $e ? 'nd' : $e ) . ')';
					?>
					<div class="pdsea-dia" style="<?php echo esc_attr( $cv ); ?>"><i></i><?php echo esc_html( $inicial[ (int) wp_date( 'N', strtotime( $d . ' 12:00' ) ) - 1 ] ); ?></div>
				<?php endforeach; ?>
				</div>
				<?php endif; ?>
				<?php if ( ! empty( $a['extra']['pasadas'] ) ) : ?>
					<p class="pdsea-sub">Pasadas · elige un día</p>
					<div class="pdsea-tabs" role="tablist">
					<?php foreach ( $a['extra']['pasadas'] as $k => $p ) : ?>
						<button type="button" role="tab" class="pdsea-run pdsea-tab" aria-selected="<?php echo 0 === $k ? 'true' : 'false'; ?>" data-pdsea-tab="<?php echo esc_attr( $a['id'] . '-' . $k ); ?>" style="--c:var(--<?php echo $p['ok'] ? 'ok' : 'fail'; ?>)"><?php echo esc_html( $p['dia'] . ' ' . wp_date( 'd/m', strtotime( $p['fecha'] . ' 12:00' ) ) ); ?></button>
					<?php endforeach; ?>
					</div>
					<?php foreach ( $a['extra']['pasadas'] as $k => $p ) : ?>
						<div class="pdsea-panel" role="tabpanel" id="pdsea-<?php echo esc_attr( $a['id'] . '-' . $k ); ?>"<?php echo 0 === $k ? '' : ' hidden'; ?>>
							<p><?php echo esc_html( $p['detalle'] ); ?></p>
							<?php if ( $p['titulares'] ) : ?>
								<ul class="pdsea-tits">
								<?php foreach ( $p['titulares'] as $t ) : ?>
									<li><?php if ( ! empty( $t['url'] ) ) : ?><a href="<?php echo esc_url( $t['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $t['titulo'] ); ?></a><?php else : ?><?php echo esc_html( $t['titulo'] ); ?><?php endif; ?><?php if ( 'rechazado' === $t['estado'] ) : ?><em>rechazado por el editor</em><?php endif; ?></li>
								<?php endforeach; ?>
								</ul>
							<?php else : ?>
								<p><?php echo $p['ok'] ? 'No se encontraron titulares en el registro de esta pasada.' : 'Esta pasada falló: no escribió artículos.'; ?></p>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>
				<?php if ( ! empty( $a['extra']['tema']['titulo'] ) ) : $tm = $a['extra']['tema']; ?>
					<div class="pdsea-tema">
						<h4><?php if ( $tm['url'] ) : ?><a href="<?php echo esc_url( $tm['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $tm['titulo'] ); ?></a><?php else : echo esc_html( $tm['titulo'] ); endif; ?></h4>
						<?php if ( $tm['notas'] ) : ?><p><?php echo esc_html( $tm['notas'] ); ?></p><?php endif; ?>
						<?php if ( $tm['ambitos'] ) : ?><small><?php echo esc_html( $tm['ambitos'] ); ?></small><?php endif; ?>
					</div>
					<?php if ( ! empty( $tm['seg'] ) ) : $sg = $tm['seg']; $d = $sg['delta']; ?>
						<div class="pdsea-seg" title="<?php echo esc_attr( $sg['desde'] ? 'Nuevos desde el ' . wp_date( 'd/m/Y', strtotime( $sg['desde'] . ' 12:00' ) ) : 'El histórico empieza hoy: los nuevos saldrán a partir de mañana' ); ?>">
							<span>Seguidores en LinkedIn</span>
							<b><?php echo esc_html( number_format_i18n( $sg['total'] ) ); ?></b>
							<?php if ( null !== $d ) : ?><em class="<?php echo $d > 0 ? 'is-up' : ( $d < 0 ? 'is-down' : '' ); ?>">(<?php echo esc_html( ( $d > 0 ? '+' : '' ) . $d ); ?>)</em><?php endif; ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( ! empty( $a['extra']['linkedin'] ) ) : $li = $a['extra']['linkedin']; $nf = function ( $v ) { return null === $v ? '—' : number_format_i18n( $v ); }; ?>
					<?php if ( count( $li['meses'] ) > 1 ) :
						$mes_es = array( 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic' );
						$datos  = array(
							'etiquetas'   => array_map( function ( $m ) use ( $mes_es ) { return $mes_es[ (int) substr( $m['mes'], 5, 2 ) - 1 ] . ' ' . substr( $m['mes'], 2, 2 ); }, $li['meses'] ),
							'impresiones' => wp_list_pluck( $li['meses'], 'impresiones' ),
							'clics'       => wp_list_pluck( $li['meses'], 'clics' ),
						);
						wp_enqueue_script( 'pdsea-chart' );
						?>
						<p class="pdsea-sub">Evolución mensual · impresiones y clics (últimos <?php echo (int) count( $li['meses'] ); ?> meses)</p>
						<div class="pdsea-chart"><canvas data-pdsea-chart="<?php echo esc_attr( wp_json_encode( $datos ) ); ?>" aria-label="Impresiones y clics por mes en LinkedIn" role="img"></canvas></div>
					<?php endif; ?>
					<?php if ( $li['posts'] ) : ?>
						<p class="pdsea-sub">Últimos posts</p>
						<ul class="pdsea-posts">
						<?php foreach ( $li['posts'] as $p ) : ?>
							<li>
								<span class="pdsea-post-f"><?php echo esc_html( $p['fecha'] ? wp_date( 'd/m', strtotime( $p['fecha'] . ' 12:00' ) ) : '' ); ?></span>
								<?php if ( $p['url'] ) : ?><a href="<?php echo esc_url( $p['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $p['texto'] ); ?></a><?php else : echo esc_html( $p['texto'] ); endif; ?>
								<span class="pdsea-post-n"><?php echo null === $p['impresiones'] ? '<span title="LinkedIn no da los datos de los posts publicados por Make">sin datos</span>' : esc_html( number_format_i18n( $p['impresiones'] ) . ' impr.' ); ?></span>
							</li>
						<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( ! empty( $a['extra']['proyectos'] ) ) : $pr = $a['extra']['proyectos']; $mx = max( 1, max( array_merge( array( 1 ), wp_list_pluck( $pr['top'], 'cambios' ) ) ) ); ?>
					<div class="pdsea-proy">
						<div class="pdsea-seg"><span>Proyectos en Obsidian</span><b><?php echo esc_html( $pr['total'] ); ?></b><em><?php echo esc_html( $pr['activos'] . ' activos el último mes' ); ?></em></div>
						<?php if ( $pr['top'] ) : ?>
							<p class="pdsea-sub">Más activos · últimos 30 días</p>
							<ul>
							<?php foreach ( $pr['top'] as $t ) : ?>
								<li title="<?php echo esc_attr( $t['cambios'] . ' ficheros cambiados' ); ?>"><span><?php echo esc_html( $t['nombre'] ); ?></span><i style="width:<?php echo esc_attr( round( 100 * $t['cambios'] / $mx ) ); ?>%"></i><small><?php echo esc_html( $t['cambios'] ); ?></small></li>
							<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $a['extra']['maquinas'] ) ) : ?>
					<p class="pdsea-sub">Última sincronización de cada equipo</p>
					<ul class="pdsea-maq">
					<?php foreach ( $a['extra']['maquinas'] as $m ) : ?>
						<li><span class="pdsea-run" style="--c:var(--<?php echo $m['ok'] ? 'ok' : 'fail'; ?>)"><?php echo esc_html( $m['nombre'] ); ?></span><span><?php echo esc_html( ( $m['ultima'] ? $m['ultima'] . ' · ' : '' ) . $m['detalle'] ); ?></span></li>
					<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ( ! empty( $a['extra']['linkedin'] ) || ! empty( $a['extra']['tema'] ) || ! empty( $a['extra']['redes'] ) ) && 'ok' === $a['estado'] ) : ?>
				<?php elseif ( ! empty( $a['extra']['haiku'] ) ) : ?>
					<blockquote class="pdsea-haiku"><?php echo nl2br( esc_html( $a['extra']['haiku'] ) ); ?></blockquote>
				<?php else : ?>
					<div class="pdsea-det"><?php echo esc_html( $a['detalle'] ); ?></div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		</div>
		<script>
		document.querySelectorAll('.pdsea [data-pdsea-tab]').forEach(function (b) {
			b.addEventListener('click', function () {
				var card = b.closest('.pdsea-card');
				card.querySelectorAll('[data-pdsea-tab]').forEach(function (x) { x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
				card.querySelectorAll('.pdsea-panel').forEach(function (p) { p.hidden = p.id !== 'pdsea-' + b.dataset.pdseaTab; });
			});
		});
		</script>
		<p class="pdsea-foot">Página privada: solo la ven los administradores. Los datos los envía el Mac mini (<code>lib/estado-dashboard.sh</code>). En el Cervell IA PDS, un equipo en rojo lleva más de 72 h sin subir nada: puede estar apagado.</p>
	</div>
	<?php
	return ob_get_clean();
}
