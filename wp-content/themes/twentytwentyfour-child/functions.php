<?php


/**
 * dataLayer para Google Tag Manager
 * ---------------------------------
 * GTM no puede deducir por sí solo el idioma de la página ni qué se está viendo,
 * así que se lo damos aquí. Con esto, cualquier etiqueta o evento que se cree
 * en GTM puede segmentar por idioma sin tocar el tema otra vez.
 *
 * Se imprime en el <head>, antes que el contenedor, porque GTM lee el dataLayer
 * al arrancar: si se imprimiera después, la primera página vista iría sin datos.
 */
function pds_datalayer() {
	$datos = [
		'pagina_idioma' => apply_filters( 'wpml_current_language', null ) ?: substr( get_bloginfo( 'language' ), 0, 2 ),
		'pagina_tipo'   => 'otro',
	];

	if ( is_front_page() ) {
		$datos['pagina_tipo'] = 'home';
	} elseif ( is_singular() ) {
		$tipo = get_post_type();
		// nombres en claro, para no tener que traducir slugs dentro de GTM
		$mapa = [
			'page'      => 'pagina',
			'post'      => 'articulo',
			'service'   => 'servicio',
			'proyecto'  => 'proyecto',
			'partners'  => 'partner',
		];
		$datos['pagina_tipo']   = $mapa[ $tipo ] ?? $tipo;
		$datos['contenido_id']  = get_the_ID();
		// el título del original en inglés: así un mismo proyecto se agrupa en los tres idiomas
		$original = apply_filters( 'wpml_object_id', get_the_ID(), $tipo, true, 'en' );
		$datos['contenido']     = get_the_title( $original );
	} elseif ( is_post_type_archive() || is_home() ) {
		$datos['pagina_tipo'] = 'listado';
	}

	echo "<script>window.dataLayer = window.dataLayer || []; window.dataLayer.push(" . wp_json_encode( $datos ) . ");</script>\n";
}
add_action( 'wp_head', 'pds_datalayer', 1 );

/* MODO OSCURO (prueba, 2026-09-29)
 * Aplica la preferencia guardada antes de pintar la página, para que no se vea
 * un destello en claro al cargar. El botón que la cambia lo pone main.js. */
function pds_modo_oscuro_head() {
	echo "<script>try{if(localStorage.getItem('pds-tema')==='oscuro')document.documentElement.classList.add('pds-dark')}catch(e){}</script>\n";
}
add_action( 'wp_head', 'pds_modo_oscuro_head', 0 );

/* Add Google Tag Manager javascript code as close to 
the opening <head> tag as possible
=====================================================*/
function add_gtm_head(){
?>
 
<!-- Google Tag Manager -->
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','GTM-P537QD7X');</script>
<!-- End Google Tag Manager -->
 
<?php 
}
// Prioridad 2 a conciencia: deja el contenedor por detrás del consent default
// de CookieYes (prioridad 1). Google avisa de que la etiqueta va "demasiado baja",
// pero es un aviso de rendimiento; declarar el consentimiento antes de cargar GTM
// es lo que evita que una etiqueta mida sin permiso. Con prioridad 1 el contenedor
// sube a ~1.000 bytes pero el consentimiento queda detrás: no compensa.
add_action( 'wp_head', 'add_gtm_head', 2 ); // tras el consent default de CookieYes y el dataLayer, ambos en prioridad 1
 
/* Add Google Tag Manager noscript codeimmediately after 
the opening <body> tag
========================================================*/
function add_gtm_body(){
?>
 
<!-- Google Tag Manager (noscript) -->
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-P537QD7X"
height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
<!-- End Google Tag Manager (noscript) -->
 
<?php 
}
add_action( 'wp_body_open', 'add_gtm_body' ); // 'body_top' no es un hook de WordPress: el noscript no llegaba a imprimirse

add_action( 'wp_enqueue_scripts', 'my_theme_enqueue_styles' );

function my_theme_enqueue_styles() {
	$parenthandle = 'parent-style'; // This is 'twentyfifteen-style' for the Twenty Fifteen theme.
	$theme        = wp_get_theme();
	wp_enqueue_style( $parenthandle,
		get_template_directory_uri() . '/style.css',
		array(),  // If the parent theme code has a dependency, copy it to here.
		$theme->parent()->get( 'Version' )
	);

	wp_enqueue_style( 'child-style',
		get_stylesheet_uri(),
		array( $parenthandle ),
		$theme->get( 'Version' ) // This only works if you have Version defined in the style header.
	);

	// Versión = fecha del fichero: al recompilar el SCSS o tocar el JS, los navegadores
	// dejan de servir la copia en caché sin tener que subir el número a mano.
	$css = get_stylesheet_directory() . '/assets/css/estils.css';
	$js  = get_stylesheet_directory() . '/assets/js/main.js';
	wp_enqueue_style( 'child-estils', get_template_directory_uri() . '-child/assets/css/estils.css',
		array(), file_exists( $css ) ? filemtime( $css ) : '1.0.0' );
	wp_enqueue_script('main',  get_template_directory_uri() . '-child/assets/js/main.js', array(),
		file_exists( $js ) ? filemtime( $js ) : '1.0.0', true);
	wp_enqueue_script('ajax',  'https://cdnjs.cloudflare.com/ajax/libs/p5.js/1.6.0/p5.min.js');
}

/**
 * iPhone (18/11/2026): la web petaba en Safari y Chrome de iOS («Hi ha hagut un problema repetidament»).
 * 1. Las ilustraciones en línea (svg.pds-il) llevan filtros feTurbulence/feDisplacementMap sobre piezas
 *    animadas; WebKit de iOS los re-rasteriza en cada fotograma y se queda sin memoria. Solo en iOS
 *    (@supports -webkit-touch-callout): sin filtros y sin la capa de grano (sin filtro saldría negra).
 *    Android y escritorio conservan la textura.
 * 2. Link Any Block Premium engancha su JS de editor a enqueue_block_assets, que también corre en el front:
 *    cargaba React y wp-block-editor (~1 MB) en cada página y un 401 a /users/me. Se saca del front;
 *    los enlaces de bloque siguen con su scripts/frontend.js.
 */
function pds_ios_i_front_lleuger() {
	if ( is_admin() ) return;
	wp_dequeue_script( 'ghub-link-any-block-script' );
	wp_dequeue_style( 'ghub-link-any-block-editor-style' );
	wp_add_inline_style( 'child-estils',
		'@supports (-webkit-touch-callout:none){svg.pds-il [filter]{filter:none!important}svg.pds-il rect[filter]:not([fill]){display:none!important}}' );
}
add_action( 'wp_enqueue_scripts', 'pds_ios_i_front_lleuger', 100 );

/* ADD ADMIN AND LOGIN STYLES */

function wpdocs_enqueue_custom_admin_style() {
	wp_register_style( 'custom_wp_admin_css', get_template_directory_uri() . '/assets/css/admin-styles.css', false, '1.0.0' );
	wp_enqueue_style( 'custom_wp_admin_css' );
}
add_action( 'admin_enqueue_scripts', 'wpdocs_enqueue_custom_admin_style' );

function login_stylesheet() {
    $css = '/assets/css/login-styles.css';
    wp_enqueue_style( 'custom-login', get_stylesheet_directory_uri() . $css, array(), filemtime( get_stylesheet_directory() . $css ) );
}
add_action( 'login_enqueue_scripts', 'login_stylesheet' );

// El logo de la página de acceso lleva a la web de PDS, no a wordpress.org.
add_filter( 'login_headerurl', function () { return home_url( '/' ); } );
add_filter( 'login_headertext', function () { return get_bloginfo( 'name' ); } );

/* ADD STYLE TO BUTTONS */

function register_button_block_style() {
	register_block_style(
		'core/button', // name of your block
		array(
			'name'  => 'arrow-button', // part of the class that gets added to the block.
			'label' => __( 'Botó amb icona', 'PDP' ),
		)
	);
  }
  add_action( 'init', 'register_button_block_style' );

/* TEMPLATE NAME */

/**
 * Set up My Child Theme's textdomain.
 *
 * Declare textdomain for this child theme.
 * Translations can be added to the /languages/ directory.
 */
function twentytwentyfour_theme_setup() {
	load_child_theme_textdomain( 'twentytwentyfour', get_stylesheet_directory() . '/languages' );
}
add_action( 'after_setup_theme', 'twentytwentyfour_theme_setup' );

/* ADMIN FEATURED PAGE */

// show featured images in dashboard
add_image_size( 'haizdesign-admin-post-featured-image', 120, 120, false );

// Add the posts and pages columns filter. They both use the same function.
add_filter('manage_posts_columns', 'haizdesign_add_post_admin_thumbnail_column', 2);
add_filter('manage_pages_columns', 'haizdesign_add_post_admin_thumbnail_column', 2);

// Add the column
function haizdesign_add_post_admin_thumbnail_column($haizdesign_columns){
    $haizdesign_columns['haizdesign_thumb'] = __('Featured Image');
    return $haizdesign_columns;
}

// Manage Post and Page Admin Panel Columns
add_action('manage_posts_custom_column', 'haizdesign_show_post_thumbnail_column', 5, 2);
add_action('manage_pages_custom_column', 'haizdesign_show_post_thumbnail_column', 5, 2);

// Get featured-thumbnail size post thumbnail and display it
function haizdesign_show_post_thumbnail_column($haizdesign_columns, $haizdesign_id){
    switch($haizdesign_columns){
        case 'haizdesign_thumb':
        if( function_exists('the_post_thumbnail') ) {
            echo the_post_thumbnail( 'haizdesign-admin-post-featured-image' );
        }
        else
            echo 'hmm… your theme doesn\'t support featured image…';
        break;
    }
}

/* POST TYPE */

/* POST TYPE — `proyecto`
   Aquí había DOS funciones idénticas registrando el mismo CPT (`cptui_register_my_cpts`
   y `cptui_register_my_cpts_proyecto`), más una tercera definición en ACF (post 10813,
   importada de CPT UI en 2024). El 2026-09-23 se deja solo esta y se desactiva la de ACF:
   el registro vive en código. */

function cptui_register_my_cpts_proyecto() {

	/**
	 * Post Type: Proyectos.
	 */

	$labels = [
		"name" => esc_html__( "Proyectos", "PDS" ),
		"singular_name" => esc_html__( "Proyecto", "PDS" ),
		"menu_name" => esc_html__( "Proyectos", "PDS" ),
		"all_items" => esc_html__( "Todos los Proyectos", "PDS" ),
		"add_new" => esc_html__( "Añadir nuevo", "PDS" ),
		"add_new_item" => esc_html__( "Añadir nuevo Proyecto", "PDS" ),
		"edit_item" => esc_html__( "Editar Proyecto", "PDS" ),
		"new_item" => esc_html__( "Nuevo Proyecto", "PDS" ),
		"view_item" => esc_html__( "Ver Proyecto", "PDS" ),
		"view_items" => esc_html__( "Ver Proyectos", "PDS" ),
		"search_items" => esc_html__( "Buscar Proyectos", "PDS" ),
		"not_found" => esc_html__( "No se ha encontrado Proyectos", "PDS" ),
		"not_found_in_trash" => esc_html__( "No se han encontrado Proyectos en la papelera", "PDS" ),
		"parent" => esc_html__( "Proyecto superior", "PDS" ),
		"featured_image" => esc_html__( "Imagen destacada para Proyecto", "PDS" ),
		"set_featured_image" => esc_html__( "Establece una imagen destacada para Proyecto", "PDS" ),
		"remove_featured_image" => esc_html__( "Eliminar la imagen destacada de Proyecto", "PDS" ),
		"use_featured_image" => esc_html__( "Usar como imagen destacada de Proyecto", "PDS" ),
		"archives" => esc_html__( "Archivos de Proyecto", "PDS" ),
		"insert_into_item" => esc_html__( "Insertar en Proyecto", "PDS" ),
		"uploaded_to_this_item" => esc_html__( "Subir a Proyecto", "PDS" ),
		"filter_items_list" => esc_html__( "Filtrar la lista de Proyectos", "PDS" ),
		"items_list_navigation" => esc_html__( "Navegación de la lista de Proyectos", "PDS" ),
		"items_list" => esc_html__( "Lista de Proyectos", "PDS" ),
		"attributes" => esc_html__( "Atributos de Proyectos", "PDS" ),
		"name_admin_bar" => esc_html__( "Proyecto", "PDS" ),
		"item_published" => esc_html__( "Proyecto publicado", "PDS" ),
		"item_published_privately" => esc_html__( "Proyecto publicado como privado.", "PDS" ),
		"item_reverted_to_draft" => esc_html__( "Proyecto devuelto a borrador.", "PDS" ),
		"item_trashed" => esc_html__( "Proyecto enviado a la papelera.", "PDS" ),
		"item_scheduled" => esc_html__( "Proyecto programado", "PDS" ),
		"item_updated" => esc_html__( "Proyecto actualizado.", "PDS" ),
		"parent_item_colon" => esc_html__( "Proyecto superior", "PDS" ),
	];

	$args = [
		"label" => esc_html__( "Proyectos", "PDS" ),
		"labels" => $labels,
		"description" => "",
		"public" => true,
		"publicly_queryable" => true,
		"show_ui" => true,
		"show_in_rest" => true,
		"rest_base" => "",
		"rest_controller_class" => "WP_REST_Posts_Controller",
		"rest_namespace" => "wp/v2",
		"has_archive" => true,
		"show_in_menu" => true,
		"show_in_nav_menus" => true,
		"delete_with_user" => false,
		"exclude_from_search" => false,
		"capability_type" => "post",
		"map_meta_cap" => true,
		"hierarchical" => true,
		"can_export" => true,
		"rewrite" => [ "slug" => "proyecto", "with_front" => true ],
		"query_var" => true,
		"supports" => [ "title", "editor", "thumbnail", "excerpt", "custom-fields", "page-attributes", "post-formats" ],
		"taxonomies" => [ "category", "post_tag" ],
		"show_in_graphql" => false,
	];

	register_post_type( "proyecto", $args );
}

add_action( 'init', 'cptui_register_my_cpts_proyecto' );

/* HIDE PATTERN */

add_action('init', function() {
    remove_theme_support('core-block-patterns');
});
  
/* EDIT PAGE */

edit_post_link( __( 'Editar', 'textdomain' ), '<p>', '</p>', null, 'btn btn-primary btn-edit-post-link' );
add_filter('the_content', 'mycontent');
add_filter('avf_template_builder_content', 'mycontent');

function mycontent( $content ) {
	if( is_singular() && is_user_logged_in() ) {
		$content = $content . '<div class="btn btn-primary edit-post-link"><a href="' . get_edit_post_link( get_the_ID(), 'Editar') . '">Editar</a></div>';
	}
	return $content;
}
/**
 * CPT `service` — las páginas de servicio.
 *
 * Se comporta como una página: mismos `supports` que `page` (incluido
 * `page-attributes`, para ordenarlos a mano) y `hierarchical`, por si algún
 * servicio cuelga de otro.
 *
 * El slug de URL es `services`, en plural. Lo era para no chocar con la
 * taxonomía `pds_service`, eliminada el 2026-09-23 al quedar este CPT como
 * única fuente de los servicios; se mantiene el plural por no cambiar URLs.
 */
function pds_register_service_cpt() {

	register_post_type( 'service', [
		'labels' => [
			'name'          => 'Servicios',
			'singular_name' => 'Servicio',
			'menu_name'     => 'Servicios',
			'add_new_item'  => 'Añadir nuevo servicio',
			'edit_item'     => 'Editar servicio',
			'all_items'     => 'Todos los servicios',
		],
		'public'        => true,
		'hierarchical'  => true,
		'has_archive'   => 'services',
		'rewrite'       => [ 'slug' => 'services', 'with_front' => false ],
		'menu_position' => 20,
		'menu_icon'     => 'dashicons-screenoptions',
		'show_in_rest'  => true,
		// Los mismos que `page`, verificados con get_all_post_type_supports('page'),
		// más `excerpt` (30/09): el extracto de cada servicio se edita desde el editor.
		'supports'      => [ 'title', 'editor', 'author', 'thumbnail', 'excerpt', 'page-attributes', 'custom-fields', 'revisions' ],
	] );
}
add_action( 'init', 'pds_register_service_cpt' );

/* ─────────────────────────────────────────────────────────────
   PARTNERS Y SOPORTE
   Migrados desde el plugin Custom Post Type UI (2026-09-19) para
   poder desactivarlo. Código generado por el propio plugin
   (cptui_get_post_type_code), con la función renombrada: el nombre
   original, cptui_register_my_cpts(), ya lo usa el registro de
   `proyecto` más arriba en este mismo fichero.
   ───────────────────────────────────────────────────────────── */

function pds_register_cpts_partners_soporte() {

	/**
	 * Post Type: Partners.
	 */

	$labels = [
		"name" => esc_html__( "Partners", "PDS" ),
		"singular_name" => esc_html__( "Partner", "PDS" ),
		"menu_name" => esc_html__( "Partners", "PDS" ),
	];

	$args = [
		"label" => esc_html__( "Partners", "PDS" ),
		"labels" => $labels,
		"description" => "",
		"public" => true,
		"publicly_queryable" => true,
		"show_ui" => true,
		"show_in_rest" => true,
		"rest_base" => "",
		"rest_controller_class" => "WP_REST_Posts_Controller",
		"rest_namespace" => "wp/v2",
		"has_archive" => false,
		"show_in_menu" => true,
		"show_in_nav_menus" => true,
		"delete_with_user" => false,
		"exclude_from_search" => false,
		"capability_type" => "post",
		"map_meta_cap" => true,
		"hierarchical" => false,
		"can_export" => false,
		"rewrite" => [ "slug" => "partners", "with_front" => true ],
		"query_var" => true,
		"supports" => [ "title", "editor", "thumbnail" ],
		"taxonomies" => [ "category", "post_tag" ],
		"show_in_graphql" => false,
	];

	register_post_type( "partners", $args );

	/**
	 * Post Type: Soportes.
	 */

	$labels = [
		"name" => esc_html__( "Soportes", "PDS" ),
		"singular_name" => esc_html__( "Soporte", "PDS" ),
	];

	$args = [
		"label" => esc_html__( "Soportes", "PDS" ),
		"labels" => $labels,
		"description" => "",
		"public" => true,
		"publicly_queryable" => true,
		"show_ui" => true,
		"show_in_rest" => true,
		"rest_base" => "",
		"rest_controller_class" => "WP_REST_Posts_Controller",
		"rest_namespace" => "wp/v2",
		"has_archive" => false,
		"show_in_menu" => true,
		"show_in_nav_menus" => true,
		"delete_with_user" => false,
		"exclude_from_search" => true,
		"capability_type" => "page",
		"map_meta_cap" => true,
		"hierarchical" => false,
		"can_export" => false,
		"rewrite" => [ "slug" => "soporte", "with_front" => true ],
		"query_var" => true,
		"menu_position" => 20,
		"menu_icon" => "dashicons-hammer",
		"supports" => [ "title", "editor", "thumbnail" ],
		"show_in_graphql" => false,
	];

	register_post_type( "soporte", $args );
}

add_action( 'init', 'pds_register_cpts_partners_soporte' );

/**
 * Traducción de los literales de los formularios de WPForms.
 *
 * WPML no puede traducirlos: los formularios son "paquetes" y su flujo pasa por
 * ATE (servicio de pago). Comprobado el 2026-09-24 que las cadenas quedan
 * registradas y visibles en String Translation, pero no llegan al front.
 *
 * Aquí se sustituyen antes de renderizar, según el idioma activo de WPML. Es
 * texto del formulario, no del plugin, así que no hay .mo que valga.
 *
 * Para añadir un formulario nuevo, añade su ID al array con sus literales.
 */
function pds_wpforms_literales() {
	return [
		14352 => [ // Contact Us (el del footer, en todas las páginas)
			'es' => [
				'submit'      => 'Enviar',
				'processing'  => 'Enviando...',
				'labels'      => [ 0 => 'Nombre de la empresa', 1 => 'Correo electrónico', 5 => 'Teléfono', 6 => 'Política de privacidad' ],
				'placeholders'=> [ 0 => '*Nombre de la empresa', 1 => '*Correo electrónico', 5 => '*Teléfono' ],
				'choices'     => [ 6 => [ 1 => '*Acepto la <a href="%PRIVACY%" target="_blank" rel="nofollow">política de privacidad</a> de Paladini Digital Solutions' ] ],
			],
			'ca' => [
				'submit'      => 'Envia',
				'processing'  => 'Enviant...',
				'labels'      => [ 0 => 'Nom de l’empresa', 1 => 'Correu electrònic', 5 => 'Telèfon', 6 => 'Política de privadesa' ],
				'placeholders'=> [ 0 => '*Nom de l’empresa', 1 => '*Correu electrònic', 5 => '*Telèfon' ],
				'choices'     => [ 6 => [ 1 => '*Accepto la <a href="%PRIVACY%" target="_blank" rel="nofollow">política de privadesa</a> de Paladini Digital Solutions' ] ],
			],
		],
		22927 => [ // PDS Schedule a meeting (home, «How do we work?»). Crea el evento en Google Calendar.
			'es' => [
				'submit'       => 'Enviar',
				'processing'   => 'Enviando...',
				'labels'       => [ 3 => 'Nombre', 2 => 'Email', 1 => 'Fecha / Hora' ],
				'placeholders' => [ 3 => 'Nombre o empresa', 2 => 'Tu email' ],
				'date_time'    => [ 1 => [ 'date' => 'Día', 'time' => 'Hora' ] ],
				'confirmation' => '¡Gracias! Hemos recibido tu petición de reunión y te escribiremos en breve.',
			],
			'ca' => [
				'submit'       => 'Envia',
				'processing'   => 'Enviant...',
				'labels'       => [ 3 => 'Nom', 2 => 'Correu', 1 => 'Data / Hora' ],
				'placeholders' => [ 3 => 'Nom o empresa', 2 => 'El teu correu' ],
				'date_time'    => [ 1 => [ 'date' => 'Dia', 'time' => 'Hora' ] ],
				'confirmation' => 'Gràcies! Hem rebut la teva petició de reunió i t’escriurem aviat.',
			],
		],
	];
}

function pds_wpforms_traducir( $form_data ) {
	if ( ! function_exists( 'icl_object_id' ) && ! defined( 'ICL_LANGUAGE_CODE' ) ) return $form_data;

	$lang = apply_filters( 'wpml_current_language', null );
	$mapa = pds_wpforms_literales();
	$id   = (int) ( $form_data['id'] ?? 0 );

	if ( ! $lang || ! isset( $mapa[ $id ][ $lang ] ) ) return $form_data;
	$t = $mapa[ $id ][ $lang ];

	// URL de la política de privacidad en el idioma actual
	$privacidad = get_permalink( apply_filters( 'wpml_object_id', 16599, 'page', true, $lang ) );

	if ( ! empty( $t['submit'] ) )     $form_data['settings']['submit_text'] = $t['submit'];
	if ( ! empty( $t['processing'] ) ) $form_data['settings']['submit_text_processing'] = $t['processing'];

	foreach ( (array) ( $t['labels'] ?? [] ) as $campo => $texto ) {
		if ( isset( $form_data['fields'][ $campo ] ) ) $form_data['fields'][ $campo ]['label'] = $texto;
	}
	foreach ( (array) ( $t['placeholders'] ?? [] ) as $campo => $texto ) {
		if ( ! isset( $form_data['fields'][ $campo ] ) ) continue;
		$form_data['fields'][ $campo ]['placeholder'] = $texto;
		// los campos "name" simples usan su propia clave
		if ( isset( $form_data['fields'][ $campo ]['simple_placeholder'] ) ) {
			$form_data['fields'][ $campo ]['simple_placeholder'] = $texto;
		}
	}
	// Campo fecha/hora: sus dos placeholders tienen claves propias.
	foreach ( (array) ( $t['date_time'] ?? [] ) as $campo => $dt ) {
		if ( ! isset( $form_data['fields'][ $campo ] ) ) continue;
		if ( isset( $dt['date'] ) ) $form_data['fields'][ $campo ]['date_placeholder'] = $dt['date'];
		if ( isset( $dt['time'] ) ) $form_data['fields'][ $campo ]['time_placeholder'] = $dt['time'];
	}
	// Mensaje de confirmación tras enviar (todas las confirmaciones del form).
	if ( ! empty( $t['confirmation'] ) ) {
		foreach ( (array) ( $form_data['settings']['confirmations'] ?? [] ) as $k => $c ) {
			$form_data['settings']['confirmations'][ $k ]['message'] = '<p>' . esc_html( $t['confirmation'] ) . '</p>';
		}
	}
	foreach ( (array) ( $t['choices'] ?? [] ) as $campo => $opciones ) {
		foreach ( $opciones as $i => $texto ) {
			if ( isset( $form_data['fields'][ $campo ]['choices'][ $i ] ) ) {
				$form_data['fields'][ $campo ]['choices'][ $i ]['label'] = str_replace( '%PRIVACY%', esc_url( $privacidad ), $texto );
			}
		}
	}
	return $form_data;
}
add_filter( 'wpforms_frontend_form_data', 'pds_wpforms_traducir' );



/**
 * Datos estructurados (Yoast).
 *
 * 1) Organización: Yoast gratuito no tiene campos para nombre corto,
 *    dirección, correo ni temas, así que se añaden aquí. Datos confirmados
 *    por Daniel el 2026-09-28.
 * 2) FAQPage: cualquier página con bloques de acordeón (core/accordion) los
 *    publica como preguntas y respuestas. Hoy, las FAQS de About en los tres
 *    idiomas. Sale del propio contenido: si se edita el acordeón, el marcado
 *    se actualiza solo. Google ya no pinta FAQ enriquecidas para webs
 *    comerciales (solo gobierno y salud), pero los buscadores con IA sí lo leen.
 */
function pds_schema_organizacion( $data ) {
	$data['alternateName'] = 'PDS';
	$data['email']         = 'contact@paladinidigital.com';
	$data['address']       = [
		'@type'           => 'PostalAddress',
		'streetAddress'   => 'Via Laietana 46, 1.º 1.ª',
		'postalCode'      => '08003',
		'addressLocality' => 'Barcelona',
		'addressCountry'  => 'ES',
	];
	$data['knowsAbout']    = [ 'Digital product design', 'Globalization and localization', 'AI implementation', 'Change management' ];
	return $data;
}
add_filter( 'wpseo_schema_organization', 'pds_schema_organizacion' );

// Recorre los bloques y devuelve [ pregunta, respuesta ] de cada acordeón.
function pds_faq_de_bloques( $blocks, &$faq = [] ) {
	foreach ( $blocks as $b ) {
		if ( 'core/accordion-item' === $b['blockName'] ) {
			$q = '';
			$a = '';
			foreach ( $b['innerBlocks'] as $hijo ) {
				if ( 'core/accordion-heading' === $hijo['blockName'] ) {
					$q = render_block( $hijo );
				} elseif ( 'core/accordion-panel' === $hijo['blockName'] ) {
					$a = render_block( $hijo );
				}
			}
			$limpia = function ( $html ) {
				// Fuera el icono del acordeón (decorativo) y un espacio entre bloques,
				// para que los párrafos de la respuesta no queden pegados.
				$html = preg_replace( '/<([a-z]+)[^>]*aria-hidden="true"[^>]*>.*?<\/\1>/s', '', $html );
				$html = preg_replace( '/<\/(p|li|h[1-6]|div)>|<br\s*\/?>/i', '$0 ', $html );
				$txt  = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
				return trim( rtrim( $txt, '+' ) );
			};
			$q = $limpia( $q );
			$a = $limpia( $a );
			if ( '' !== $q && '' !== $a ) {
				$faq[] = [ $q, $a ];
			}
			continue;
		}
		if ( ! empty( $b['innerBlocks'] ) ) {
			pds_faq_de_bloques( $b['innerBlocks'], $faq );
		}
	}
	return $faq;
}

function pds_schema_faq( $graph, $context ) {
	if ( ! is_singular() ) {
		return $graph;
	}
	$contenido = get_post_field( 'post_content', get_queried_object_id() );
	if ( false === strpos( $contenido, '<!-- wp:accordion' ) ) {
		return $graph;
	}
	$faq = pds_faq_de_bloques( parse_blocks( $contenido ) );
	if ( ! $faq ) {
		return $graph;
	}
	$graph[] = [
		'@type'            => 'FAQPage',
		'@id'              => $context->canonical . '#faq',
		'isPartOf'         => [ '@id' => $context->canonical ],
		'inLanguage'       => str_replace( '_', '-', get_locale() ),
		'mainEntity'       => array_map(
			function ( $qa ) {
				return [
					'@type'          => 'Question',
					'name'           => $qa[0],
					'acceptedAnswer' => [ '@type' => 'Answer', 'text' => $qa[1] ],
				];
			},
			$faq
		),
	];
	return $graph;
}
add_filter( 'wpseo_schema_graph', 'pds_schema_faq', 10, 2 );


/**
 * Logo animado: el SVG del logo va en línea en vez de como <img>, para poder
 * animar el círculo y las letras por separado (CSS en _logo.scss, JS en main.js).
 *
 * Estructura que se genera:
 * - .pds-logo__text: grupo de las letras, recortado por un clip que excluye el
 *   círculo; así, al deslizarse a la izquierda, las letras «se meten» bajo él.
 * - .pds-logo__letter: cada letra, con --d (0–1) según su posición horizontal,
 *   para que aparezcan de izquierda a derecha.
 * - .pds-logo__circle: el círculo con PDS, encima de las letras.
 * - .pds-logo__hit: área transparente del círculo para detectar el hover (las
 *   letras PDS son huecos y no recibirían el ratón).
 * Si el logo no es un SVG legible, se deja el <img> original.
 */
function pds_logo_svg_en_linea( $html ) {
	if ( is_admin() || false === strpos( $html, 'custom-logo' ) ) {
		return $html;
	}
	$id   = (int) get_theme_mod( 'custom_logo' );
	$file = $id ? get_attached_file( $id ) : '';
	if ( ! $file || '.svg' !== strtolower( substr( $file, -4 ) ) || ! is_readable( $file ) ) {
		return $html;
	}

	$doc = new DOMDocument();
	if ( ! @$doc->loadXML( file_get_contents( $file ) ) ) {
		return $html;
	}
	$svg   = $doc->documentElement;
	$paths = $svg->getElementsByTagName( 'path' );
	if ( $paths->length < 2 ) {
		return $html;
	}
	$viewbox = $svg->getAttribute( 'viewBox' ) ?: '0 0 271 100';
	list( , , $vw, $vh ) = array_map( 'floatval', preg_split( '/[\s,]+/', trim( $viewbox ) ) );

	// Primer trazado = círculo; el resto, letras. Posición x del primer punto de cada letra.
	$circulo = $paths->item( 0 )->getAttribute( 'd' );
	$letras  = [];
	for ( $i = 1; $i < $paths->length; $i++ ) {
		$p = $paths->item( $i );
		preg_match( '/^\s*M\s*(-?[\d.]+)/i', $p->getAttribute( 'd' ), $m );
		$letras[] = [ 'd' => $p->getAttribute( 'd' ), 'fill' => $p->getAttribute( 'fill' ) ?: 'black', 'x' => isset( $m[1] ) ? (float) $m[1] : 0 ];
	}
	$xs   = array_column( $letras, 'x' );
	$xmin = min( $xs );
	$rang = max( max( $xs ) - $xmin, 1 );

	static $n = 0;
	$n++;
	$clip = 'pds-logo-clip-' . $n;
	$alt  = preg_match( '/alt="([^"]*)"/', $html, $m ) ? $m[1] : get_bloginfo( 'name' );

	// Radio del círculo a partir de la altura del viewBox (el logo lo tiene de 0 a $vh).
	$r = $vh / 2;
	$c = sprintf( 'M%1$s %2$sA%2$s %2$s 0 1 1 0 %2$sA%2$s %2$s 0 1 1 %1$s %2$sZ', $r * 2, $r );

	$out  = sprintf( '<svg class="custom-logo pds-logo" viewBox="%s" role="img" aria-label="%s" xmlns="http://www.w3.org/2000/svg">', esc_attr( $viewbox ), esc_attr( $alt ) );
	$out .= sprintf( '<defs><clipPath id="%s"><path clip-rule="evenodd" d="M%s 0H%s V%s H%s Z %s"/></clipPath></defs>', $clip, $r, $vw, $vh, $r, $c );
	$out .= sprintf( '<g class="pds-logo__text" clip-path="url(#%s)"><g class="pds-logo__track">', $clip );
	foreach ( $letras as $l ) {
		$out .= sprintf( '<path class="pds-logo__letter" style="--d:%s" d="%s" fill="%s"/>', round( ( $l['x'] - $xmin ) / $rang, 3 ), esc_attr( $l['d'] ), esc_attr( $l['fill'] ) );
	}
	$out .= '</g></g>';
	$out .= sprintf( '<path class="pds-logo__circle" d="%s" fill="%s"/>', esc_attr( $circulo ), esc_attr( $paths->item( 0 )->getAttribute( 'fill' ) ?: '#0000FF' ) );
	$out .= sprintf( '<circle class="pds-logo__hit" cx="%1$s" cy="%1$s" r="%1$s" fill="transparent"/>', $r );
	$out .= '</svg>';

	return preg_replace( '/<img[^>]*class="custom-logo"[^>]*>/', $out, $html, 1 );
}
add_filter( 'get_custom_logo', 'pds_logo_svg_en_linea' );


/**
 * Textos fijos de las plantillas (17/11/2026). WPML no traduce las plantillas (wp_template),
 * así que los títulos escritos en ellas salen en inglés en es/ca. Se traducen aquí, solo
 * en bloques de título cuyo texto es exactamente el de la lista.
 * Ahora: «Services» de la plantilla de los servicios (sección de servicios relacionados).
 */
function pds_textos_plantilla( $html, $block ) {
	if ( 'core/heading' !== ( $block['blockName'] ?? '' ) ) {
		return $html;
	}
	$lang = apply_filters( 'wpml_current_language', 'en' );
	if ( 'en' === $lang ) {
		return $html;
	}
	$textos = array(
		'Services' => array( 'es' => 'Servicios', 'ca' => 'Serveis' ),
	);
	foreach ( $textos as $en => $tr ) {
		if ( isset( $tr[ $lang ] ) ) {
			$html = preg_replace( '/(<h[1-6]\b[^>]*>)\s*' . preg_quote( $en, '/' ) . '\s*(<\/h[1-6]>)/', '${1}' . $tr[ $lang ] . '${2}', $html, 1 );
		}
	}
	return $html;
}
add_filter( 'render_block', 'pds_textos_plantilla', 10, 2 );


/**
 * Insights: filtro de categorías en píldoras ([pds_insights_filtres]).
 * Saca las categorías de las entradas publicadas en el idioma activo, sin «PDS»
 * (la tienen casi todas) ni «Uncategorized». El filtrado lo hace main.js en el
 * cliente, con las clases category-<slug> que WordPress pone en cada tarjeta.
 */
function pds_insights_filtres() {
	$lang  = apply_filters( 'wpml_current_language', 'en' );
	$tots  = [ 'en' => 'All', 'es' => 'Todos', 'ca' => 'Tots' ][ $lang ] ?? 'All';
	$aria  = [ 'en' => 'Filter by topic', 'es' => 'Filtrar por tema', 'ca' => 'Filtra per tema' ][ $lang ] ?? 'Filter by topic';
	$fora  = [ 'pds', 'uncategorized', 'sin-categoria', 'sense-categoria' ];
	$posts = get_posts( [ 'post_type' => 'post', 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => false ] );

	$cats = [];
	foreach ( $posts as $id ) {
		foreach ( get_the_category( $id ) as $t ) {
			if ( in_array( $t->slug, $fora, true ) ) {
				continue;
			}
			if ( ! isset( $cats[ $t->slug ] ) ) {
				$cats[ $t->slug ] = [ 'name' => $t->name, 'n' => 0 ];
			}
			$cats[ $t->slug ]['n']++;
		}
	}
	uasort( $cats, fn( $a, $b ) => $b['n'] <=> $a['n'] ?: strcasecmp( $a['name'], $b['name'] ) );

	$out  = sprintf( '<nav class="pds-insights-filtres" aria-label="%s">', esc_attr( $aria ) );
	$out .= sprintf( '<button type="button" class="is-actiu" data-cat="*" aria-pressed="true">%s</button>', esc_html( $tots ) );
	foreach ( $cats as $slug => $c ) {
		$out .= sprintf( '<button type="button" data-cat="%s" aria-pressed="false">%s</button>', esc_attr( $slug ), esc_html( $c['name'] ) );
	}
	return $out . '</nav>';
}
add_shortcode( 'pds_insights_filtres', 'pds_insights_filtres' );


/**
 * Menús por idioma (13/11/2026). El header es uno solo para los tres idiomas y su bloque
 * de navegación apunta al menú en (Menu2025, #18689). WPML no cambia solo el `ref` del
 * bloque: aquí se sustituye por la traducción del menú en el idioma activo (Menu2025 ES
 * #24392 y CA #24393, registradas como traducciones en WPML). Vale también para el
 * menú de móvil (la superposición usa el mismo menú).
 */
function pds_navegacio_per_idioma( $block ) {
	if ( 'core/navigation' === ( $block['blockName'] ?? '' ) && ! empty( $block['attrs']['ref'] ) ) {
		$t = apply_filters( 'wpml_object_id', (int) $block['attrs']['ref'], 'wp_navigation', true );
		if ( $t ) {
			$block['attrs']['ref'] = (int) $t;
		}
	}
	return $block;
}
add_filter( 'render_block_data', 'pds_navegacio_per_idioma' );


/**
 * Ilustraciones animadas de los servicios (15/11/2026).
 *
 * Las 4 ilustraciones (uploads/2026/11/pds-servei-*-v3.svg) llevan la animación en CSS
 * dentro del propio SVG. Dentro de un <img> la animación no puede reaccionar a la página,
 * así que en las tarjetas (imagen destacada) y en la apertura de las fichas (bloque de
 * imagen) se cambia el <img> por el SVG en línea. Conserva la clase y el estilo del <img>
 * (proporción, radio) y recorta como object-fit: cover. El disparo (al entrar en pantalla
 * y al pasar el ratón) está en main.js. Donde sigue como <img> (chat, miniaturas) se ve
 * quieto en su estado final.
 */
function pds_il_servei_en_linea( $html, $block ) {
	if ( ! in_array( $block['blockName'] ?? '', array( 'core/post-featured-image', 'core/image' ), true ) || false === strpos( $html, 'pds-servei-' ) ) {
		return $html;
	}
	return preg_replace_callback(
		'/<img\b[^>]*\bsrc="[^"]*\/(pds-servei-[a-z-]+-v3\.svg)"[^>]*>/',
		function ( $m ) {
			static $cache = array();
			$file = wp_get_upload_dir()['basedir'] . '/2026/11/' . $m[1];
			if ( ! isset( $cache[ $file ] ) ) {
				$cache[ $file ] = is_readable( $file ) ? file_get_contents( $file ) : '';
			}
			$svg = $cache[ $file ];
			if ( '' === $svg ) {
				return $m[0];
			}
			$class = preg_match( '/\bclass="([^"]*)"/', $m[0], $c ) ? $c[1] : '';
			$style = preg_match( '/\bstyle="([^"]*)"/', $m[0], $s ) ? $s[1] : '';
			// El aria-label del SVG está en inglés: si el <img> trae alt (traducido en es/ca), manda el alt.
			if ( preg_match( '/\balt="([^"]+)"/', $m[0], $a ) ) {
				$svg = preg_replace( '/(<svg\b[^>]*\baria-label=")[^"]*"/', '${1}' . $a[1] . '"', $svg, 1 );
			}
			return preg_replace(
				'/<svg\b([^>]*)\bclass="pds-il"/',
				'<svg$1class="pds-il ' . esc_attr( $class ) . '" style="' . esc_attr( $style ) . '" preserveAspectRatio="xMidYMid slice"',
				$svg,
				1
			);
		},
		$html
	);
}
add_filter( 'render_block', 'pds_il_servei_en_linea', 10, 2 );

/**
 * Saca del sitemap de Yoast los archivos /services/ y /proyecto/ de cualquier idioma.
 * Redirigen (301, .htaccess) a las páginas Services y Solutions; WPML los añade igualmente en es y ca.
 */
function pds_sitemap_sin_archivos( $output, $url ) {
	$path = isset( $url['loc'] ) ? (string) wp_parse_url( $url['loc'], PHP_URL_PATH ) : '';
	return preg_match( '#^/(?:(?:es|ca)/)?(?:services|proyecto)/?$#', $path ) ? '' : $output;
}
add_filter( 'wpseo_sitemap_url', 'pds_sitemap_sin_archivos', 20, 2 );
