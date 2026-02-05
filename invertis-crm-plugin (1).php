<?php
/**
 * Plugin Name:       INVERTIS CRM
 * Plugin URI:        https://invertis.com.mx/
 * Description:       Plugin personalizado para gestionar el CRM de INVERTIS.
 * Version:           2.6.0
 * Author:            Andre Vazquez
 * Author URI:        https://invertis.com.mx/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       invertis-crm
 */

// Evita el acceso directo al archivo
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}


/**
 * -------------------------------------------------------------------------
 * Seguridad / utilidades internas (sin cambiar la funcionalidad ni el diseño)
 * -------------------------------------------------------------------------
 */

if ( ! defined( 'INVERTIS_CRM_VERSION' ) ) {
    define( 'INVERTIS_CRM_VERSION', '2.6.0' );
}
if ( ! defined( 'INVERTIS_CRM_APP_PATH' ) ) {
    define( 'INVERTIS_CRM_APP_PATH', '/app' );
}

/** Devuelve true si el usuario actual es administrador/maestro del CRM. */
function invertis_crm_is_master_user() {
    return current_user_can( 'manage_options' );
}

/** Devuelve true si el usuario actual pertenece a un rol del CRM. */
function invertis_crm_is_crm_user() {
    if ( ! is_user_logged_in() ) {
        return false;
    }
    $user = wp_get_current_user();
    $roles = is_array( $user->roles ) ? $user->roles : [];
    return invertis_crm_is_master_user() || in_array( 'usuario_maestro', $roles, true ) || in_array( 'usuario_estandar', $roles, true );
}

/** Sanitiza y valida un redirect para evitar open-redirect. */
function invertis_crm_sanitize_redirect_url( $url, $fallback ) {
    $url = is_string( $url ) ? wp_unslash( $url ) : '';
    $url = esc_url_raw( $url );
    return wp_validate_redirect( $url, $fallback );
}

/** Valida que un post exista y sea de uno de los tipos permitidos. */
function invertis_crm_validate_post_id( $post_id, array $allowed_post_types ) {
    $post_id = absint( $post_id );
    if ( $post_id <= 0 ) {
        return false;
    }
    $pt = get_post_type( $post_id );
    return $pt && in_array( $pt, $allowed_post_types, true );
}

/** Parse seguro de YYYY-MM. Devuelve [anio, mes] o [0, 0]. */
function invertis_crm_parse_year_month( $ym ) {
    $ym = sanitize_text_field( (string) $ym );
    if ( ! preg_match( '/^\d{4}-\d{2}$/', $ym ) ) {
        return [ 0, 0 ];
    }
    [ $y, $m ] = array_map( 'intval', explode( '-', $ym ) );
    if ( $y < 2000 || $y > 2100 || $m < 1 || $m > 12 ) {
        return [ 0, 0 ];
    }
    return [ $y, $m ];
}

/** Semana del mes válida (1..5). */
function invertis_crm_validate_week( $week ) {
    $week = absint( $week );
    return ( $week >= 1 && $week <= 5 ) ? $week : 0;
}

/**
 * Si no es admin, valida que la entidad (agente/supervision) esté asignada al usuario.
 * Nota: depende de ACF (get_field). Si ACF no está disponible, solo admin puede continuar.
 */
function invertis_crm_user_can_access_entity( $user_id, $entidad_id ) {
    $user_id   = absint( $user_id );
    $entidad_id = absint( $entidad_id );

    if ( invertis_crm_is_master_user() ) {
        return true;
    }

    if ( ! function_exists( 'get_field' ) ) {
        return false;
    }

    if ( ! invertis_crm_validate_post_id( $entidad_id, [ 'agente', 'supervision' ] ) ) {
        return false;
    }

    $asignaciones = get_field( 'asignaciones_del_crm', 'user_' . $user_id );
    if ( empty( $asignaciones ) || ! is_array( $asignaciones ) ) {
        return false;
    }

    foreach ( $asignaciones as $post ) {
        if ( isset( $post->ID ) && (int) $post->ID === $entidad_id ) {
            return true;
        }
    }

    return false;
}

/**
 * Helper: prepara SQL solo si hay parámetros (evita warnings cuando no hay placeholders).
 */
function invertis_crm_prepare_sql( $sql, array $params ) {
    global $wpdb;
    if ( empty( $params ) ) {
        return $sql;
    }
    return $wpdb->prepare( $sql, $params );
}

// --- FASE 1: ESTRUCTURA DE DATOS (CPTs, Roles, Tablas) ---

/**
 * Función que se ejecuta al activar el plugin.
 * Registra roles de usuario y crea tablas de base de datos.
 */
function invertis_crm_activar() {
    // 1. Registrar Roles de Usuario
    $admin_role = get_role( 'administrator' );
    $admin_caps = $admin_role ? (array) $admin_role->capabilities : [ 'read' => true ];

    if ( ! get_role( 'usuario_maestro' ) ) {
        add_role( 'usuario_maestro', 'Usuario Maestro (CRM)', $admin_caps );
    }

    $subscriber_role  = get_role( 'subscriber' );
    $suscriptor_caps  = $subscriber_role ? (array) $subscriber_role->capabilities : [ 'read' => true ];

    if ( ! get_role( 'usuario_estandar' ) ) {
        add_role(
            'usuario_estandar',
            'Usuario Estándar (CRM)',
            array_merge( $suscriptor_caps, [ 'read' => true ] )
        );
    }

    // 2. Crear Tablas de Base de Datos
    invertis_crm_crear_tablas_db();
}
register_activation_hook( __FILE__, 'invertis_crm_activar' );


/**
 * Registra todos los Tipos de Contenido Personalizado (CPTs) para el CRM.
 */
function invertis_crm_registrar_cpts() {
    $labels_comunes = [
        'name'                => _x( '%s', 'Post Type General Name', 'invertis-crm' ),
        'singular_name'       => _x( '%s', 'Post Type Singular Name', 'invertis-crm' ),
        'menu_name'           => __( '%s', 'invertis-crm' ),
        'all_items'           => __( 'Todos los %s', 'invertis-crm' ),
        'view_item'           => __( 'Ver %s', 'invertis-crm' ),
        'add_new_item'        => __( 'Añadir nuevo %s', 'invertis-crm' ),
        'add_new'             => __( 'Añadir nuevo', 'invertis-crm' ),
        'edit_item'           => __( 'Editar %s', 'invertis-crm' ),
        'update_item'         => __( 'Actualizar %s', 'invertis-crm' ),
        'search_items'        => __( 'Buscar %s', 'invertis-crm' ),
        'not_found'           => __( 'No encontrado', 'invertis-crm' ),
        'not_found_in_trash'  => __( 'No encontrado en la papelera', 'invertis-crm' ),
    ];

    $args_comunes = [
        'public'              => false, // No son públicos en el front-end
        'show_ui'             => true,  // Sí se muestran en wp-admin
        'show_in_menu'        => 'invertis-crm-dashboard', // Se agrupa en el menú de admin
        'supports'            => ['title'], // Solo necesitamos un campo de título
        'hierarchical'        => false,
        'publicly_queryable'  => false,
        'capability_type'     => 'post',
        'show_in_rest'        => true, // Para futura compatibilidad con API
    ];

    register_post_type( 'agente', array_merge( $args_comunes, [ 'labels' => array_map( function($s) { return sprintf($s, 'Agentes'); }, $labels_comunes ), 'menu_icon' => 'dashicons-businessman' ]) );
    register_post_type( 'supervision', array_merge( $args_comunes, [ 'labels' => array_map( function($s) { return sprintf($s, 'Supervisiones'); }, $labels_comunes ), 'menu_icon' => 'dashicons-groups' ]) );
    register_post_type( 'dependencia', array_merge( $args_comunes, [ 'labels' => array_map( function($s) { return sprintf($s, 'Dependencias'); }, $labels_comunes ), 'menu_icon' => 'dashicons-building' ]) );
    register_post_type( 'alianza', array_merge( $args_comunes, [ 'labels' => array_map( function($s) { return sprintf($s, 'Alianzas'); }, $labels_comunes ), 'menu_icon' => 'dashicons-networking' ]) );
    register_post_type( 'meta', array_merge( $args_comunes, [ 'labels' => array_map( function($s) { return sprintf($s, 'Metas'); }, $labels_comunes ), 'menu_icon' => 'dashicons-chart-line' ]) );
}

function invertis_crm_register_cpts_init() {
    if ( is_admin() ) {
        invertis_crm_registrar_cpts();
    }
}
add_action( 'init', 'invertis_crm_register_cpts_init', 5 );


/**
 * Crea las tablas personalizadas en la base de datos.
 */
function invertis_crm_crear_tablas_db() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    $prefijo_tablas = $wpdb->prefix;

    $tabla_emision = $prefijo_tablas . 'emision_semanal';
    $sql_emision = "CREATE TABLE $tabla_emision (
        id INT NOT NULL AUTO_INCREMENT,
        registrado_por_usuario_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        entidad_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        dependencia_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        anio SMALLINT NOT NULL DEFAULT 0,
        semana SMALLINT NOT NULL DEFAULT 0,
        cantidad_polizas INT NOT NULL DEFAULT 0,
        prima_anualizada DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        prima_excedente DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        fecha_registro DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
        mes SMALLINT NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY idx_usuario (registrado_por_usuario_id),
        KEY idx_entidad (entidad_id),
        KEY idx_dependencia (dependencia_id),
        KEY idx_periodo (anio, mes, semana)
    ) $charset_collate;";
    dbDelta( $sql_emision );

    // Modificado: Aseguramos campos prima_adicional y solicitudes_adicionales
    $tabla_ventas = $prefijo_tablas . 'ventas_mensuales';
    $sql_ventas = "CREATE TABLE $tabla_ventas (
        id INT NOT NULL AUTO_INCREMENT,
        registrado_por_usuario_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        entidad_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        dependencia_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        anio SMALLINT NOT NULL DEFAULT 0,
        mes SMALLINT NOT NULL DEFAULT 0,
        total_solicitudes INT NOT NULL DEFAULT 0,
        solicitudes_adicionales INT NOT NULL DEFAULT 0,
        prima_anualizada DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        prima_excedente DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        prima_adicional DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        fecha_registro DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_usuario (registrado_por_usuario_id),
        KEY idx_entidad (entidad_id),
        KEY idx_dependencia (dependencia_id),
        KEY idx_periodo (anio, mes)
    ) $charset_collate;";
    dbDelta( $sql_ventas );

    $tabla_ventas_semanal = $prefijo_tablas . 'ventas_semanal';
    $sql_ventas_semanal = "CREATE TABLE $tabla_ventas_semanal (
        id INT NOT NULL AUTO_INCREMENT,
        registrado_por_usuario_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        entidad_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        dependencia_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        anio SMALLINT NOT NULL DEFAULT 0,
        semana SMALLINT NOT NULL DEFAULT 0,
        cantidad_polizas INT NOT NULL DEFAULT 0,
        prima_anualizada DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        prima_excedente DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        fecha_registro DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
        mes SMALLINT NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY idx_usuario (registrado_por_usuario_id),
        KEY idx_entidad (entidad_id),
        KEY idx_dependencia (dependencia_id),
        KEY idx_periodo (anio, mes, semana)
    ) $charset_collate;";
    dbDelta( $sql_ventas_semanal );
}

function invertis_crm_check_db_structure() {
    global $wpdb;
    $tabla_emision = $wpdb->prefix . 'emision_semanal';
    $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
    
    // Check mes in emision_semanal
    $col_mes_existe = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
         WHERE table_schema = %s AND table_name = %s AND column_name = 'mes'",
        DB_NAME, $tabla_emision
    ) );

    if ( $col_mes_existe == 0 ) {
        $wpdb->query("ALTER TABLE $tabla_emision ADD mes SMALLINT NOT NULL DEFAULT 0 AFTER fecha_registro");
    }

    // Check prima_adicional in ventas_mensuales
    $col_adicional_existe = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
         WHERE table_schema = %s AND table_name = %s AND column_name = 'prima_adicional'",
        DB_NAME, $tabla_ventas
    ) );

    if ( $col_adicional_existe == 0 ) {
        $wpdb->query("ALTER TABLE $tabla_ventas ADD prima_adicional DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER prima_excedente");
    }

    // Check solicitudes_adicionales in ventas_mensuales
    $col_sol_adicional_existe = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
         WHERE table_schema = %s AND table_name = %s AND column_name = 'solicitudes_adicionales'",
        DB_NAME, $tabla_ventas
    ) );

    if ( $col_sol_adicional_existe == 0 ) {
        $wpdb->query("ALTER TABLE $tabla_ventas ADD solicitudes_adicionales INT NOT NULL DEFAULT 0 AFTER total_solicitudes");
    }

    invertis_crm_crear_tablas_db();
}
add_action( 'admin_init', 'invertis_crm_check_db_structure' );



// --- FASE 3: BACK-END (MENÚS DE ADMIN Y MANEJADORES) ---

function invertis_crm_admin_menu() {
    add_menu_page( 'INVERTIS CRM', 'INVERTIS CRM', 'manage_options', 'invertis-crm-dashboard', 'invertis_crm_render_admin_dashboard_proxy', 'dashicons-analytics', 20 );
    add_submenu_page( 'invertis-crm-dashboard', 'Dashboard', 'Dashboard', 'manage_options', 'invertis-crm-dashboard', 'invertis_crm_render_admin_dashboard_proxy' );
    
    add_submenu_page( 'invertis-crm-dashboard', 'Consultar Emisiones', 'Consultar Emisiones', 'manage_options', 'invertis-crm-consulta-emision', 'invertis_crm_render_consulta_emision_page' );
    add_submenu_page( 'invertis-crm-dashboard', 'Consultar Ventas', 'Consultar Ventas', 'manage_options', 'invertis-crm-consulta-ventas', 'invertis_crm_render_consulta_ventas_page' );
    add_submenu_page( 'invertis-crm-dashboard', 'Consultar Ventas Semanal', 'Consultar Ventas Semanal', 'manage_options', 'invertis-crm-consulta-ventas-semanal', 'invertis_crm_render_consulta_ventas_semanal_page' );
    
    add_submenu_page( 'invertis-crm-dashboard', 'Reportes', 'Reportes', 'manage_options', 'invertis-crm-reportes', 'invertis_crm_render_reportes_page' );

    // Páginas ocultas
    add_submenu_page( null, 'Emisión Semanal', 'Emisión Semanal', 'read', 'invertis-crm-emision', '__return_empty_string' );
    add_submenu_page( null, 'Ventas Mensuales', 'Ventas Mensuales', 'read', 'invertis-crm-ventas', '__return_empty_string' );
    add_submenu_page( null, 'Ventas Semanal', 'Ventas Semanal', 'read', 'invertis-crm-ventas-semanal', '__return_empty_string' );

    add_submenu_page( 'invertis-crm-dashboard', 'Usuarios y Asignaciones', 'Usuarios', 'manage_options', 'users.php' );

    add_submenu_page( null, 'Editar Registro de Emisión', 'Editar Emisión', 'manage_options', 'invertis-crm-edit-emision', 'invertis_crm_render_edit_emision_page' );
    add_submenu_page( null, 'Editar Registro de Venta', 'Editar Venta', 'manage_options', 'invertis-crm-edit-venta', 'invertis_crm_render_edit_venta_page' );
    add_submenu_page( null, 'Editar Registro de Venta Semanal', 'Editar Venta Semanal', 'manage_options', 'invertis-crm-edit-venta-semanal', 'invertis_crm_render_edit_venta_semanal_page' );
}
add_action( 'admin_menu', 'invertis_crm_admin_menu' );

function invertis_crm_render_admin_dashboard_proxy() {
    echo '<div class="wrap"><h1>Dashboard del CRM</h1><p>Los formularios de registro y el dashboard principal ahora se encuentran en la <a href="' . esc_url( home_url('/app') ) . '">aplicación de front-end</a>.</p><p>Usa los submenús de "INVERTIS CRM" para gestionar entidades (Agentes, Metas, etc.) y consultar datos.</p></div>';
}


/**
 * Manejador para acciones (Ej. Eliminar, Actualizar)
 */
function invertis_crm_action_handler() {
    global $wpdb;

    if ( isset($_GET['action']) && $_GET['action'] == 'delete-emision' && isset($_GET['item_id']) ) {
        if ( ! isset($_GET['_wpnonce']) || ! wp_verify_nonce( $_GET['_wpnonce'], 'delete_emision_nonce_' . $_GET['item_id'] ) ) {
            wp_die('Error de seguridad (nonce).');
        }
        if ( ! current_user_can('manage_options') ) {
            wp_die('No tienes permisos para eliminar este registro.');
        }
        $item_id = intval($_GET['item_id']);
        $tabla_emision = $wpdb->prefix . 'emision_semanal';
        $wpdb->delete( $tabla_emision, [ 'id' => $item_id ], [ '%d' ] );
        
        $redirect_url = admin_url('admin.php?page=invertis-crm-consulta-emision&message=deleted');
        wp_redirect($redirect_url);
        exit;
    }

    if ( isset($_GET['action']) && $_GET['action'] == 'delete-venta' && isset($_GET['item_id']) ) {
        if ( ! isset($_GET['_wpnonce']) || ! wp_verify_nonce( $_GET['_wpnonce'], 'delete_venta_nonce_' . $_GET['item_id'] ) ) {
            wp_die('Error de seguridad (nonce).');
        }
        if ( ! current_user_can('manage_options') ) {
            wp_die('No tienes permisos para eliminar este registro.');
        }
        $item_id = intval($_GET['item_id']);
        $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
        $wpdb->delete( $tabla_ventas, [ 'id' => $item_id ], [ '%d' ] );
        
        $redirect_url = admin_url('admin.php?page=invertis-crm-consulta-ventas&message=deleted');
        wp_redirect($redirect_url);
        exit;
    }

    if ( isset($_GET['action']) && $_GET['action'] == 'delete-venta-semanal' && isset($_GET['item_id']) ) {
        if ( ! isset($_GET['_wpnonce']) || ! wp_verify_nonce( $_GET['_wpnonce'], 'delete_venta_semanal_nonce_' . $_GET['item_id'] ) ) {
            wp_die('Error de seguridad (nonce).');
        }
        if ( ! current_user_can('manage_options') ) {
            wp_die('No tienes permisos para eliminar este registro.');
        }
        $item_id = intval($_GET['item_id']);
        $tabla_ventas_semanal = $wpdb->prefix . 'ventas_semanal';
        $wpdb->delete( $tabla_ventas_semanal, [ 'id' => $item_id ], [ '%d' ] );
        
        $redirect_url = admin_url('admin.php?page=invertis-crm-consulta-ventas-semanal&message=deleted');
        wp_redirect($redirect_url);
        exit;
    }
}
add_action( 'admin_init', 'invertis_crm_action_handler' );

function invertis_crm_change_admin_bar_logo() {
    global $wp_admin_bar;
    $wp_admin_bar->add_node( array(
        'id'    => 'invertis-logo',
        'title' => '<img src="https://i.imgur.com/rxnLPL3.png" style="height: 20px; vertical-align: middle; margin-right: 5px; float: left; padding-top: 6px;" alt="INVERTIS Logo"> INVERTIS CRM',
        'href'  => admin_url(),
        'meta'  => array(
            'title' => 'INVERTIS CRM Dashboard',
        ),
    ) );
    $wp_admin_bar->remove_node( 'wp-logo' );
}
add_action( 'admin_bar_menu', 'invertis_crm_change_admin_bar_logo', 999 );


// --- FASE 4: NUEVA APP DE FRONT-END (Login, Shortcode, AJAX) ---

function invertis_crm_login_redirect( $redirect_to, $request, $user ) {
    if ( $user instanceof WP_User && isset( $user->roles ) && is_array( $user->roles ) ) {
        if ( in_array( 'usuario_maestro', $user->roles, true ) || in_array( 'usuario_estandar', $user->roles, true ) ) {
            $fallback = home_url( INVERTIS_CRM_APP_PATH );

            // Evita open-redirect: solo permite destinos validados por WP.
            $target = isset( $_POST['redirect_to'] ) ? invertis_crm_sanitize_redirect_url( $_POST['redirect_to'], $fallback ) : $fallback;

            // Limpia banderas de error en el querystring
            return remove_query_arg( 'login', $target );
        }
    }

    return $redirect_to;
}
add_filter( 'login_redirect', 'invertis_crm_login_redirect', 10, 3 );


function invertis_crm_block_admin_access() {
    // Permite admin-post para guardar formularios y admin-ajax.
    $posted_action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
    $allowed_post_actions = [
        'invertis_crm_guardar_emision',
        'invertis_crm_guardar_ventas',
        'invertis_crm_guardar_ventas_semanal',
    ];
    $is_saving_form = in_array( $posted_action, $allowed_post_actions, true );

    // Solo bloquea WP-ADMIN para usuarios CRM no-admin. (Evita usar current_user_can() con roles)
    if ( invertis_crm_is_crm_user() && ! invertis_crm_is_master_user() && ! wp_doing_ajax() && ! $is_saving_form ) {
        wp_safe_redirect( home_url( INVERTIS_CRM_APP_PATH ) );
        exit;
    }
}
add_action( 'admin_init', 'invertis_crm_block_admin_access' );

function invertis_crm_login_failed_redirect( $username ) {
    $fallback = home_url( INVERTIS_CRM_APP_PATH );
    $referer  = wp_get_referer();

    // Evita open-redirect: solo redirige a URLs del mismo host.
    if ( $referer ) {
        $host      = wp_parse_url( $referer, PHP_URL_HOST );
        $site_host = wp_parse_url( home_url(), PHP_URL_HOST );

        if ( $host && $site_host && strtolower( $host ) === strtolower( $site_host ) ) {
            $target = add_query_arg( 'login', 'failed', $referer );
            wp_safe_redirect( invertis_crm_sanitize_redirect_url( $target, $fallback ) );
            exit;
        }
    }

    wp_safe_redirect( add_query_arg( 'login', 'failed', $fallback ) );
    exit;
}
add_action( 'wp_login_failed', 'invertis_crm_login_failed_redirect' );

add_action('after_setup_theme', function() {
    // Oculta la barra solo para usuarios del CRM (evita chequeos por rol con current_user_can).
    if ( invertis_crm_is_crm_user() ) {
        show_admin_bar(false);
    }
});
/**
 * 4. Crear el Shortcode [invertis_crm_app] que renderiza la aplicación.
 */
function invertis_crm_render_app_shell_shortcode() {

    invertis_crm_registrar_cpts();

    // --- PARTE 1: Usuario NO Conectado ---
    if ( ! is_user_logged_in() ) {
        
        $redirect_url = home_url('/app');
        $login_error = ( isset($_GET['login']) && $_GET['login'] == 'failed' ) 
            ? '<p id="login-error" class="text-center text-red-500 text-sm h-4">Usuario o contraseña incorrectos.</p>' 
            : '<p id="login-error" class="text-center text-red-500 text-sm h-4"></p>';

        ob_start();
        ?>
        <script src="https://cdn.tailwindcss.com?ver=2.3.5"></script>
        <link rel="stylesheet" href="https://rsms.me/inter/inter.css?ver=2.3.5">
        
        <style>
            html, body { height: 100%; margin: 0; padding: 0; font-family: 'Inter', sans-serif; }
            body { background-color: #111827 !important; }
            .fade-in { animation: fadeIn 0.5s ease-in-out; }
            @keyframes fadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
            
            #page > header, #page > footer, #masthead, #colophon, .site-header, .site-footer { display: none !important; }
            #primary, #content, .entry-content, article, .post, .page { margin: 0 !important; padding: 0 !important; max-width: none !important; background: transparent !important; }
        </style>

        <div id="login-view" class="flex items-center justify-center min-h-screen bg-gray-900">
            <div class="w-full max-w-md p-8 space-y-8 bg-white rounded-xl shadow-lg fade-in">
                <div class="text-center">
                    <img src="https://i.imgur.com/AV2yBSI.png" alt="INVERTIS CRM Logo">
                    <p class="mt-4 text-lg text-gray-500">Intelligent Vertical Information System</p>
                    <p class="mt-6 text-gray-500">Bienvenido. Por favor, inicia sesión.</p>
                </div>
                
                <form id="login-form" class="mt-8 space-y-6" method="post" action="<?php echo esc_url( site_url('wp-login.php', 'login_post') ); ?>">
                    <div>
                        <label for="username" class="sr-only">Usuario</label>
                        <input id="username" name="log" type="text" required class="w-full px-4 py-3 text-gray-700 bg-gray-100 border-transparent rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 focus:bg-white" placeholder="Usuario">
                    </div>
                    <div>
                        <label for="password" class="sr-only">Contraseña</label>
                        <input id="password" name="pwd" type="password" required class="w-full px-4 py-3 text-gray-700 bg-gray-100 border-transparent rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 focus:bg-white" placeholder="Contraseña">
                    </div>
                    <div>
                        <button type="submit" class="w-full px-4 py-3 font-semibold text-white bg-blue-600 rounded-lg hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500 transition-transform transform hover:scale-105">
                            Iniciar Sesión
                        </button>
                    </div>
                    <?php echo $login_error; ?>
                    <input type="hidden" name="redirect_to" value="<?php echo esc_url($redirect_url); ?>">
                </form>
            </div>
        </div>

        <?php
        return ob_get_clean();
    }

    // --- PARTE 2: Usuario SÍ Conectado (Mostrar la App CRM) ---
    
    $user = wp_get_current_user();
    ob_start();
    ?>
    
    <script src="https://cdn.tailwindcss.com?ver=2.3.5"></script>
    <link rel="stylesheet" href="https://rsms.me/inter/inter.css?ver=2.3.5">
    <link rel="stylesheet" href="<?php echo esc_url( includes_url('css/dashicons.min.css') ); ?>">


    <style>
        body { font-family: 'Inter', sans-serif; }
        .crm-app-wrapper { font-family: 'Inter', sans-serif; }
        .crm-fade-in { animation: crmFadeIn 0.5s ease-in-out; }
        @keyframes crmFadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        
        .crm-dashboard-grid {
            display: grid;
            grid-template-columns: 250px 1fr;
            min-height: 100vh;
            background-color: #f3f4f6;
        }

        #page > header, #page > footer, #masthead, #colophon, .site-header, .site-footer { display: none !important; }
        #primary, #content, .entry-content, article, .post, .page { margin: 0 !important; padding: 0 !important; max-width: none !important; background: transparent !important; }

        /* --- Barra Lateral --- */
        .crm-sidebar {
            background-color: #1f2937;
            color: #d1d5db;
            display: flex;
            flex-direction: column;
        }
        .crm-sidebar-header {
            padding: 1.5rem;
            text-align: center;
            border-bottom: 1px solid #374151;
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .crm-sidebar-header img { height: 8rem; width: auto; }
        .crm-sidebar-header h2 { margin-top: 0.5rem; font-size: 1.125rem; font-weight: 600; color: #fff; }
        .crm-sidebar-header p { margin-top: 0.25rem; font-size: 0.75rem; color: #60a5fa; }
        .crm-sidebar nav { flex-grow: 1; padding: 1rem; display: flex; flex-direction: column; gap: 0.5rem; }
        .crm-sidebar nav a {
            display: flex; align-items: center; padding: 0.625rem 1rem; font-size: 0.875rem; font-weight: 500;
            border-radius: 0.375rem; color: #d1d5db; text-decoration: none; transition: background-color 0.2s, color 0.2s;
        }
        .crm-sidebar nav a:hover { background-color: #374151; color: #fff; }
        .crm-sidebar nav a.active { background-color: #0c4a6e; color: #fff; }
        .crm-sidebar nav a svg { margin-right: 0.75rem; height: 1.25rem; width: 1.25rem; }
        .crm-sidebar-footer { padding: 1rem; border-top: 1px solid #374151; }
        .crm-sidebar-footer a {
            display: flex; align-items: center; justify-content: center; width: 100%; padding: 0.5rem 1rem;
            font-size: 0.875rem; font-weight: 500; color: #fff; background-color: #dc2626; border-radius: 0.375rem; text-decoration: none;
        }
        .crm-sidebar-footer a:hover { background-color: #b91c1c; }
        
        .crm-main-content { padding: 2rem; overflow-y: auto; max-height: 100vh; }
        #crm-content-area { max-width: 1024px; margin-left: auto; margin-right: auto; }
        
        .form-container, .crm-progreso-widget, .crm-filters, .crm-consulta-tabla {
            max-width: 100% !important; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            background: #fff; padding: 20px; border-radius: 8px;
        }
        h1.crm-page-title { font-size: 1.875rem; font-weight: 700; color: #111827; margin-bottom: 0.5rem; }
        p.crm-page-subtitle { font-size: 1rem; color: #4b5563; margin-top: 0; margin-bottom: 1.5rem; }
        .crm-no-meta { border-left: 4px solid #f5a623; background: #fff8e5; padding: 15px 20px; }
        
        #crm-loader { font-size: 1.5rem; color: #6b7280; text-align: center; padding: 4rem; }
        
        .form-table { width: 100%; }
        .form-table th { width: 150px; padding: 15px 10px 15px 0; text-align: left; font-weight: 600; }
        .form-table td { padding: 10px 0; }
        .form-table input[type="month"], .form-table select { width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 0.375rem; }
        .form-section-header { font-size: 1.2em; font-weight: 600; border-bottom: 1px solid #ddd; padding: 20px 0; }
        
        .dependencia-row, .dependencia-row-ventas, .dependencia-row-ventas-semanal { display: grid; gap: 10px; align-items: center; padding: 10px; border-bottom: 1px solid #f0f0f0; }
        .dependencia-row { grid-template-columns: 3fr 1fr 1.5fr 1.5fr auto; }
        /* Ajustado para Ventas Mensuales: Dep(1) Sol(2) SolAdic(3) Prima(4) Exc(5) PrimaAdic(6) Del(7) */
        .dependencia-row-ventas { grid-template-columns: 2fr 0.8fr 0.8fr 1fr 1fr 1fr auto; } 
        .dependencia-row-ventas-semanal { grid-template-columns: 3fr 1fr 1.5fr 1.5fr auto; }
        
        .dependencia-row:last-child, .dependencia-row-ventas:last-child, .dependencia-row-ventas-semanal:last-child { border-bottom: 0; }
        .dependencia-row label, .dependencia-row-ventas label, .dependencia-row-ventas-semanal label { display: none; }
        .dependencia-row input, .dependencia-row select, .dependencia-row-ventas input, .dependencia-row-ventas select, .dependencia-row-ventas-semanal input, .dependencia-row-ventas-semanal select { 
            width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 0.375rem; 
        }
        .remove-row-btn { background: #f87171; color: white; border: 0; border-radius: 50%; width: 28px; height: 28px; font-size: 18px; cursor: pointer; line-height: 28px; text-align: center; }
        .remove-row-btn:hover { background: #ef4444; }
        .button.add-row-btn { 
            margin-top: 15px; background: #f1f5f9; color: #0f172a; border: 1px solid #cbd5e1; padding: 8px 15px; border-radius: 0.375rem; cursor: pointer;
            font-weight: 600; text-decoration: none;
        }
        .button.add-row-btn:hover { background: #e2e8f0; }
        .button.add-row-btn .dashicons { margin-right: 5px; }
        
        input[type="submit"], .button-primary {
            background-color: #2563eb; color: white; font-weight: 600; padding: 10px 20px; border: 0; border-radius: 0.375rem; cursor: pointer; text-transform: none; font-size: 0.875rem;
        }
        input[type="submit"]:hover, .button-primary:hover { background-color: #1d4ed8; }
        
        .crm-filters { background: #fff; padding: 15px; border-radius: 8px 8px 0 0; border: 1px solid #ccd0d4; border-bottom: 0; display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; }
        .crm-filter-group { display: flex; align-items: center; gap: 0.5rem; }
        .crm-filters input, .crm-filters select { margin-right: 0; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 0.375rem; }
        .crm-filters label { font-size: 0.875rem; font-weight: 500; color: #374151; flex-shrink: 0; }
        .crm-filters input[type="number"] { width: 100px; }
        .crm-filters input[type="month"] { width: auto; }
        .crm-filters select { min-width: 200px; }
        .crm-filters-buttons { margin-left: auto; display: flex; gap: 0.5rem; align-items: center; }

        .crm-consulta-tabla { width: 100%; background: #fff; border-collapse: collapse; border-radius: 0 0 8px 8px; box-shadow: 0 1px 1px rgba(0,0,0,.04); border: 1px solid #ccd0d4; }
        .crm-consulta-tabla th, .crm-consulta-tabla td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #f0f0f0; }
        .crm-consulta-tabla th { background: #f9f9f9; font-weight: 600; }
        .crm-consulta-tabla tbody tr:hover { background: #f5f5f5; }
        .crm-consulta-tabla td .row-actions { opacity: 0; padding-top: 5px; transition: opacity 0.2s; font-size: 0.875rem; }
        .crm-consulta-tabla tr:hover .row-actions { opacity: 1; }
        .crm-consulta-tabla .row-actions a { color: #2563eb; text-decoration: none; }
        .crm-consulta-tabla .row-actions a:hover { text-decoration: underline; }
        .crm-consulta-tabla .row-actions .delete a { color: #b32d2e; }
        .crm-consulta-tabla .row-actions .delete a:hover { color: #ef4444; }

        .crm-progreso-widget { background-color: #ffffff; border-radius: 0.75rem; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -2px rgba(0, 0, 0, 0.1); }
        .crm-progreso-widget .crm-progreso-header { padding: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid #e5e7eb; }
        .crm-progreso-widget .crm-progreso-header h2 { font-size: 1.125rem; font-weight: 600; color: #111827; }
        .crm-progreso-widget .crm-progreso-header p { font-size: 0.875rem; color: #6b7280; margin: 0; }
        
        .crm-progreso-barra-fondo { background-color: #e5e7eb; border-radius: 9999px; height: 12px; width: 100%; overflow: hidden; }
        .crm-progreso-barra-relleno { background-image: linear-gradient(to right, #3b82f6, #2563eb); border-radius: 9999px; height: 100%; }
        .crm-progreso-porcentaje { font-size: 0.875rem; color: #374151; margin-top: 8px; }

        .crm-progreso-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.5rem; padding: 1.5rem; }
        .stat-card { display: flex; align-items: center; gap: 1rem; }
        .stat-card-icon { flex-shrink: 0; display: flex; align-items: center; justify-content: center; height: 3rem; width: 3rem; border-radius: 9999px; }
        .stat-card-icon.blue { background-color: #dbeafe; color: #2563eb; }
        .stat-card-icon.green { background-color: #d1fae5; color: #059669; }
        .stat-card-icon.gray { background-color: #e5e7eb; color: #4b5563; }
        .stat-card-icon svg { height: 1.5rem; width: 1.5rem; }
        .stat-card-content .label { font-size: 0.875rem; color: #6b7280; font-weight: 500; }
        .stat-card-content .monto { font-size: 1.5rem; font-weight: 700; color: #111827; }
        .crm-progreso-barra-container { padding: 0 1.5rem 1.5rem 1.5rem; }

        #crm-dashboard-filters { display: flex; gap: 1rem; align-items: center; background: transparent; padding: 0; margin-bottom: 1.5rem; box-shadow: none; }
        #crm-dashboard-filters label { font-weight: 600; color: #374151; }
        #crm-dashboard-filters input[type="month"] { padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 0.375rem; }

        /* Estilos Tarjetas Menú Principal */
        .menu-card {
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            padding: 3rem 2rem; background: white; border-radius: 1rem; border: 1px solid #e5e7eb;
            text-decoration: none; color: #1f2937; transition: all 0.3s ease; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
            text-align: center;
        }
        .menu-card:hover { transform: translateY(-5px); box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1); border-color: #93c5fd; }
        .menu-card-icon { width: 4rem; height: 4rem; margin-bottom: 1.5rem; border-radius: 0.75rem; display: flex; align-items: center; justify-content: center; }
        .menu-card h3 { font-size: 1.25rem; font-weight: 700; margin-bottom: 0.5rem; }
        .menu-card p { font-size: 0.875rem; color: #6b7280; }
        
        .icon-emision { background-color: #ecfdf5; color: #059669; }
        .icon-ventas-sem { background-color: #eff6ff; color: #2563eb; }
        .icon-ventas-men { background-color: #eef2ff; color: #4f46e5; }
        
        /* Estilos para Tabla de Bonos */
        .tabla-bonos { width: 100%; border-collapse: collapse; margin-top: 1.5rem; }
        .tabla-bonos th, .tabla-bonos td { padding: 12px; border-bottom: 1px solid #e5e7eb; text-align: left; }
        .tabla-bonos th { background-color: #f9fafb; font-weight: 600; color: #374151; }
        .tabla-bonos td.monto { font-family: monospace; font-weight: 600; }
        .bono-success { color: #059669; font-weight: bold; }
        .bono-neutral { color: #6b7280; }

    </style>

    <div class="crm-app-wrapper crm-fade-in">
        <div class="crm-dashboard-grid">
            <!-- Barra Lateral de Navegación -->
            <aside class="crm-sidebar">
                <div class="crm-sidebar-header">
                    <img src="https://i.imgur.com/leg47Qx.png" alt="INVERTIS CRM Logo">
                    <h2>INVERTIS CRM</h2>
                    <p><?php echo esc_html( $user->display_name ); ?></p>
                </div>
                
                <nav id="crm-main-nav">
                    <!-- Botón de Menú Principal -->
                    <a href="#main-menu" class="crm-nav-link active">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12l8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25" /></svg>
                        Menú Principal
                    </a>

                    <?php if ( current_user_can('manage_options') ) : ?>
                    <a href="#dashboard" class="crm-nav-link">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3v11.25A2.25 2.25 0 006 16.5h12M3.75 3h16.5v11.25c0 1.242-.98 2.25-2.18 2.25H6.082c-1.122-.051-2.09-.7-2.433-1.688C3.12 14.19 3 13.01 3 11.625V3z" /></svg>
                        Dashboard
                    </a>
                    <a href="#bonos-comisiones" class="crm-nav-link">
                       <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m-3-2.818l.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.768 0-1.536.219-2.121.659L9 13.182z" /></svg>
                        Bonos y Comisiones
                    </a>
                    <?php endif; ?>

                    <a href="#emision-semanal" class="crm-nav-link">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5" /></svg>
                        Emisión
                    </a>
                    
                    <a href="#ventas-semanal" class="crm-nav-link">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M10.125 2.25h-4.5c-1.125 0-2.25.9-2.25 2.25v15c0 1.125.9 2.25 2.25 2.25h10.5c1.125 0 2.25-.9 2.25-2.25v-15c0-1.125-.9-2.25-2.25-2.25h-4.5m-1.875 0l-1.875-1.875m1.875 0V.75m0 1.5h1.875m-1.875 0l1.875 1.875m0 0V.75m0 1.5h-1.875m1.875 0l-1.875 1.875M9 7.5h.008v.008H9V7.5zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM12 7.5h.008v.008H12V7.5zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM14.625 7.5h.008v.008h-.008V7.5zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM9 11.25h.008v.008H9v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM12 11.25h.008v.008H12v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM14.625 11.25h.008v.008h-.008v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM9 15h.008v.008H9v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM12 15h.008v.008H12v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM14.625 15h.008v.008h-.008v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" /></svg>
                        Ventas Semanal
                    </a>
                    
                    <a href="#ventas-mensuales" class="crm-nav-link">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h15.75c.621 0 1.125.504 1.125 1.125v6.75C21 20.496 20.496 21 19.875 21H4.125A1.125 1.125 0 013 19.875v-6.75zM3 8.625c0-.621.504-1.125 1.125-1.125h15.75c.621 0 1.125.504 1.125 1.125v3.375c0 .621-.504 1.125-1.125 1.125H4.125A1.125 1.125 0 013 12V8.625zM3 3C3 2.447 3.447 2 4 2h16c.553 0 1 .447 1 1v3.125c0 .621-.504 1.125-1.125 1.125H4.125A1.125 1.125 0 013 6.125V3z" /></svg>
                        Ventas Mensuales
                    </a>

                    <?php if ( current_user_can('manage_options') ) : // Solo para Usuario Maestro ?>
                        <hr style="border-color: #374151; margin: 0.5rem 0;">
                        <a href="<?php echo esc_url( admin_url('admin.php?page=invertis-crm-dashboard') ); ?>" class="crm-nav-link" target="_blank">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M18 18.72a9.094 9.094 0 003.741-.479 3 3 0 00-4.682-2.72m.94 3.198l.001.031c0 .225-.012.447-.037.666l-.014.123c-.044.396-.088.79-.138 1.177-.05.387-.105.768-.166 1.141a4.5 4.5 0 01-1.44 2.262l.003-.001c-.617.55-.828 1.343-1.025 2.131-.201.786-.442 1.566-.72 2.298C9.73 21.03 9.227 21 8.706 21c-1.131 0-2.176-.43-2.966-1.134l-.004-.001C5.03 19.165 4.5 18.23 4.5 17.218c0-.986.412-1.854 1.05-2.522l.002-.002zm11.25-4.242c.383-.343.636-.84.636-1.392 0-.964-.784-1.748-1.748-1.748S13.5 10.12 13.5 11.084c0 .552.253 1.05.636 1.392m3.374-3.374c.383-.343.636-.84.636-1.392 0-.964-.784-1.748-1.748-1.748S13.5 6.62 13.5 7.584c0 .552.253 1.05.636 1.392m-3.374-3.374c.383-.343.636-.84.636-1.392 0-.964-.784-1.748-1.748-1.748S10.125 3.12 10.125 4.084c0 .552.253 1.05.636 1.392m-3.374 3.374c.383-.343.636-.84.636-1.392 0-.964-.784-1.748-1.748-1.748S6.75 6.62 6.75 7.584c0 .552.253 1.05.636 1.392M6 12a3 3 0 11-6 0 3 3 0 016 0zm12 0a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                            Gestión (Admin)
                        </a>
                    <?php endif; ?>
                </nav>

                <div class="crm-sidebar-footer">
                    <a href="<?php echo esc_url( wp_logout_url( home_url('/app') ) ); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" /></svg>
                        Cerrar Sesión
                    </a>
                </div>
            </aside>

            <!-- Contenido Principal -->
            <main class="crm-main-content">
                <div id="crm-content-area">
                    <!-- El contenido de AJAX se cargará aquí -->
                    <div id="crm-loader">Cargando...</div>
                </div>
            </main>
        </div>
    </div>

    <!-- JavaScript para la Navegación AJAX -->
    <script type="text/javascript">
        document.addEventListener('DOMContentLoaded', function() {
            const contentArea = document.getElementById('crm-content-area');
            const navLinks = document.querySelectorAll('.crm-nav-link');
            const adminAjaxUrl = '<?php echo esc_url( admin_url('admin-ajax.php') ); ?>';
            
            const defaultPage = 'main-menu';

            function loadCrmContent(pageSlug, queryParams = '') {
                if (!contentArea) return;
                
                contentArea.innerHTML = '<div id="crm-loader">Cargando...</div>';

                const formData = new FormData();
                formData.append('action', 'invertis_crm_get_page_content');
                formData.append('page', pageSlug);
                formData.append('query_params', queryParams);
                formData.append('security', '<?php echo wp_create_nonce("invertis_crm_ajax_nonce"); ?>');

                fetch(adminAjaxUrl, {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.text())
                .then(html => {
                    contentArea.innerHTML = html;
                    
                    if (pageSlug === 'emision-semanal') {
                        initializeDynamicForm('add-emision-row', 'emision-rows-container', 'emision-row-template');
                    }
                    if (pageSlug === 'ventas-mensuales') {
                        initializeDynamicForm('add-ventas-row', 'ventas-rows-container', 'ventas-row-template');
                    }
                    if (pageSlug === 'ventas-semanal') {
                        initializeDynamicForm('add-ventas-semanal-row', 'ventas-semanal-rows-container', 'ventas-semanal-row-template');
                    }
                    
                    // Re-enganchar formularios de filtro (consultas y bonos)
                    const filterForm = contentArea.querySelector('.crm-filters');
                    if(filterForm) {
                        filterForm.addEventListener('submit', handleFilterSubmit);
                    }
                    
                    const dashboardFilterForm = contentArea.querySelector('#crm-dashboard-filters');
                    if(dashboardFilterForm) {
                        dashboardFilterForm.addEventListener('submit', handleDashboardFilterSubmit);
                    }

                    // Enganchar clicks en los botones del Menú Principal
                    const menuCards = contentArea.querySelectorAll('.menu-card');
                    menuCards.forEach(card => {
                        card.addEventListener('click', function(e) {
                            e.preventDefault();
                            const slug = this.getAttribute('href').substring(1);
                            
                            navLinks.forEach(link => link.classList.remove('active'));
                            const activeLink = document.querySelector(`.crm-nav-link[href="#${slug}"]`);
                            if (activeLink) activeLink.classList.add('active');

                            loadCrmContent(slug);
                            history.pushState(null, '', '#' + slug);
                        });
                    });
                })
                .catch(error => {
                    console.error('Error al cargar contenido:', error);
                    contentArea.innerHTML = '<div class="crm-no-meta"><p><strong>Error:</strong> No se pudo cargar el contenido. Por favor, intente de nuevo.</p></div>';
                });
            }
            
            function handleFilterSubmit(e) {
                e.preventDefault();
                const form = e.target;
                
                // Si es el formulario de bonos o una consulta estándar
                let pageSlug = '';
                if (form.querySelector('input[name="page"]')) {
                    pageSlug = form.querySelector('input[name="page"]').value;
                    // Limpieza de slugs viejos
                    pageSlug = pageSlug.replace('invertis-crm-consulta-', 'consultar-');
                }
                
                const formData = new URLSearchParams(new FormData(form)).toString();
                loadCrmContent(pageSlug, formData);
            }

            function handleDashboardFilterSubmit(e) {
                e.preventDefault();
                const form = e.target;
                const formData = new URLSearchParams(new FormData(form)).toString();
                loadCrmContent('dashboard', formData);
            }

            function handleNavClick(e) {
                if (e.currentTarget.target === '_blank') {
                    return;
                }
                
                e.preventDefault();
                const pageSlug = e.currentTarget.hash.substring(1);
                
                navLinks.forEach(link => link.classList.remove('active'));
                e.currentTarget.classList.add('active');

                loadCrmContent(pageSlug);
                history.pushState(null, '', e.currentTarget.href);
            }

            navLinks.forEach(link => {
                link.addEventListener('click', handleNavClick);
            });
            
            window.addEventListener('popstate', (event) => {
                let initialPage = window.location.hash.substring(1) || defaultPage;
                
                const validPages = ['main-menu', 'dashboard', 'bonos-comisiones', 'emision-semanal', 'ventas-mensuales', 'ventas-semanal'];
                if ( ! validPages.includes(initialPage) ) {
                    initialPage = defaultPage;
                }
                
                navLinks.forEach(link => link.classList.toggle('active', link.hash === '#' + initialPage));
                loadCrmContent(initialPage);
            });

            // --- Carga Inicial ---
            let initialPage = window.location.hash.substring(1) || defaultPage;
            
            const urlParams = new URLSearchParams(window.location.search).toString();

            if (window.location.search) {
                history.replaceState(null, '', window.location.pathname + window.location.hash);
            }
            
            const validPages = ['main-menu', 'dashboard', 'bonos-comisiones', 'emision-semanal', 'ventas-mensuales', 'ventas-semanal'];
            if ( ! validPages.includes(initialPage) ) {
                initialPage = defaultPage;
            }

            navLinks.forEach(link => link.classList.toggle('active', link.hash === '#' + initialPage));
            loadCrmContent(initialPage, urlParams);

            function initializeDynamicForm(btnId, containerId, templateId) {
                document.body.addEventListener('click', function(e) {
                    if (e.target && e.target.id === btnId) {
                        const container = document.getElementById(containerId);
                        const template = document.getElementById(templateId);
                        
                        function addRow() {
                            if (template && template.content) {
                                const clone = template.content.cloneNode(true);
                                const originalSelect = template.content.querySelector('.dependencia-select');
                                const newSelect = clone.querySelector('.dependencia-select');
                                if (originalSelect && newSelect) {
                                     newSelect.innerHTML = originalSelect.innerHTML;
                                }
                                container.appendChild(clone);
                            }
                        }
                        addRow();
                    }
                });

                const container = document.getElementById(containerId);
                if (container && container.children.length === 0) {
                    const template = document.getElementById(templateId);
                    if (template && template.content) {
                        const clone = template.content.cloneNode(true);
                        const originalSelect = template.content.querySelector('.dependencia-select');
                        const newSelect = clone.querySelector('.dependencia-select');
                        if (originalSelect && newSelect) {
                            newSelect.innerHTML = originalSelect.innerHTML;
                        }
                        container.appendChild(clone);
                    }
                }
            }
        });
    </script>
    
    <?php
    return ob_get_clean();
}
add_shortcode( 'invertis_crm_app', 'invertis_crm_render_app_shell_shortcode' );


/**
 * 4. El manejador de AJAX para cargar el contenido de las páginas.
 */
function invertis_crm_get_page_content_ajax() {
    check_ajax_referer( 'invertis_crm_ajax_nonce', 'security' );
    
    if ( ! function_exists('get_field') ) {
        echo '<div class="crm-no-meta"><p><strong>Error Crítico:</strong> El plugin "Advanced Custom Fields (ACF)" es necesario y no está activo o no se pudo cargar. Por favor, contacte al administrador del sitio.</p></div>';
        wp_die();
    }
    
    $page_slug = isset($_POST['page']) ? sanitize_text_field($_POST['page']) : 'main-menu';
    
    $query_params = [];
    if ( isset($_POST['query_params']) && ! empty($_POST['query_params']) ) {
        parse_str($_POST['query_params'], $query_params);
    }

    if ( ($page_slug === 'dashboard' || $page_slug === 'bonos-comisiones') && ! current_user_can('manage_options') ) {
        echo '<div class="crm-no-meta"><p>No tienes permisos para ver esta página.</p></div>';
        wp_die();
    }

    if ( ! defined('DONOTCACHEPAGE') ) {
        define('DONOTCACHEPAGE', true);
    }
    // Cabeceras anti-cache compatibles con WP.
    nocache_headers();
switch ($page_slug) {
        case 'main-menu':
            echo invertis_crm_get_main_menu_content($query_params);
            break;
        case 'dashboard':
            echo invertis_crm_get_dashboard_content($query_params);
            break;
        case 'bonos-comisiones':
            echo invertis_crm_get_bonos_content($query_params);
            break;
        case 'emision-semanal':
            echo invertis_crm_get_emision_form();
            break;
        case 'ventas-mensuales':
            echo invertis_crm_get_ventas_form();
            break;
        case 'ventas-semanal':
            echo invertis_crm_get_ventas_semanal_form();
            break;
        default:
            echo '<h1>Página no encontrada</h1><p>El contenido solicitado no existe.</p>';
            break;
    }

    wp_die();
}
add_action( 'wp_ajax_invertis_crm_get_page_content', 'invertis_crm_get_page_content_ajax' );


// --- FASE 5: REFACTORIZACIÓN DE FUNCIONES DE RENDERIZADO ---

/**
 * NUEVA FUNCIÓN: Contenido del Menú Principal
 */
function invertis_crm_get_main_menu_content($params = []) {
    ob_start();
    ?>
    <div class="crm-fade-in">
        <h1 class="crm-page-title">Menú Principal</h1>
        <p class="crm-page-subtitle">Selecciona una opción para comenzar.</p>

        <?php 
        // Mensajes de éxito/error al volver al menú
        if ( isset($params['message']) ) {
            if ( $params['message'] == 'success-emision' ) {
                echo '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6 rounded shadow-sm" role="alert"><p class="font-bold">¡Éxito!</p><p>Registros de emisión guardados correctamente.</p></div>';
            }
            elseif ( $params['message'] == 'success-ventas' ) {
                echo '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6 rounded shadow-sm" role="alert"><p class="font-bold">¡Éxito!</p><p>Registros de ventas mensuales guardados correctamente.</p></div>';
            }
            elseif ( $params['message'] == 'success-ventas-semanal' ) {
                echo '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6 rounded shadow-sm" role="alert"><p class="font-bold">¡Éxito!</p><p>Registros de ventas semanal guardados correctamente.</p></div>';
            }
            elseif ( strpos($params['message'], 'error') !== false ) {
                echo '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-6 rounded shadow-sm" role="alert"><p class="font-bold">Error</p><p>Hubo un problema al guardar los registros.</p></div>';
            }
        }
        ?>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mt-4">
            <!-- Botón Emisión -->
            <a href="#emision-semanal" class="menu-card border-green-200 hover:bg-green-50">
                <div class="menu-card-icon icon-emision">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-10 h-10"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 002.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 00-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 00.75-.75 2.25 2.25 0 00-.1-.664m-5.8 0A2.251 2.251 0 0113.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25zM6.75 12h.008v.008H6.75V12zm0 3h.008v.008H6.75V15zm0 3h.008v.008H6.75V18z" /></svg>
                </div>
                <h3>Emisión</h3>
                <p>Registrar Pólizas Semanales</p>
            </a>

            <!-- Botón Ventas Semanal -->
            <a href="#ventas-semanal" class="menu-card border-blue-200 hover:bg-blue-50">
                <div class="menu-card-icon icon-ventas-sem">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-10 h-10"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h15.75c.621 0 1.125.504 1.125 1.125v6.75C21 20.496 20.496 21 19.875 21H4.125A1.125 1.125 0 013 19.875v-6.75zM3 8.625c0-.621.504-1.125 1.125-1.125h15.75c.621 0 1.125.504 1.125 1.125v3.375c0 .621-.504 1.125-1.125 1.125H4.125A1.125 1.125 0 013 12V8.625zM3 3C3 2.447 3.447 2 4 2h16c.553 0 1 .447 1 1v3.125c0 .621-.504 1.125-1.125 1.125H4.125A1.125 1.125 0 013 6.125V3z" /></svg>
                </div>
                <h3>Ventas Semanal</h3>
                <p>Registro Semanal de Ventas</p>
            </a>

            <!-- Botón Ventas Mensual -->
            <a href="#ventas-mensuales" class="menu-card border-indigo-200 hover:bg-indigo-50">
                <div class="menu-card-icon icon-ventas-men">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-10 h-10"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 6a7.5 7.5 0 107.5 7.5h-7.5V6z" /><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 10.5H21A7.5 7.5 0 0013.5 3v7.5z" /></svg>
                </div>
                <h3>Ventas Mensuales</h3>
                <p>Consolidado Mensual</p>
            </a>
        </div>
    </div>
    <?php
    return ob_get_clean();
}


function invertis_crm_get_dashboard_content($filters = []) {
    if ( ! function_exists('get_field') ) {
        return '<div class="crm-no-meta"><p><strong>Error:</strong> El plugin "Advanced Custom Fields (ACF)" es necesario y no está activo.</p></div>';
    }
    
    global $wpdb;
    ob_start();
    
    $filtro_mes_anio = $filters['filtro-mes'] ?? date('Y-m');
    list($current_year, $current_month) = explode('-', $filtro_mes_anio);
    $current_year = intval($current_year);
    $current_month = intval($current_month);

    $meta_mensual_valor = 0;
    $total_produccion_mes_emisiones = 0;
    $total_polizas_mes_emisiones = 0;

    $meta_mensual_args = [
        'post_type' => 'meta', 'posts_per_page' => 1,
        'meta_query' => [
            'relation' => 'AND',
            ['key' => 'anio', 'value' => $current_year, 'compare' => '='],
            ['key' => 'mes', 'value' => $current_month, 'compare' => '='],
            ['key' => 'tipo', 'value' => 'mensual', 'compare' => '='],
        ],
        'cache_results' => false,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ];
    $meta_mensual_query = new WP_Query($meta_mensual_args);
    if ( $meta_mensual_query->have_posts() ) {
        $meta_mensual_query->the_post();
        $meta_mensual_valor = (float) get_field('meta_prima_de_seguro');
        wp_reset_postdata();
    }

    $tabla_emision = $wpdb->prefix . 'emision_semanal';
    $sql_emisiones = $wpdb->prepare(
        "SELECT SUM(prima_anualizada + prima_excedente) as total_prima, SUM(cantidad_polizas) as total_polizas 
         FROM $tabla_emision 
         WHERE anio = %d AND mes = %d",
        $current_year,
        $current_month
    );
    $resultados_emisiones = $wpdb->get_row($sql_emisiones);
    $total_produccion_mes_emisiones = (float) $resultados_emisiones->total_prima;
    $total_polizas_mes_emisiones = (int) $resultados_emisiones->total_polizas;

    $porcentaje_mensual = 0;
    if ( $meta_mensual_valor > 0 ) {
        $porcentaje_mensual = ( $total_produccion_mes_emisiones / $meta_mensual_valor ) * 100;
    }
    $porcentaje_mensual_display = min(100, $porcentaje_mensual);


    $meta_anual_valor = 0;
    $total_produccion_anual_ventas = 0;
    $total_solicitudes_anual_ventas = 0;

    $meta_anual_args = [
        'post_type' => 'meta', 'posts_per_page' => 1,
        'meta_query' => [
            'relation' => 'AND',
            ['key' => 'anio', 'value' => $current_year, 'compare' => '='], 
            ['key' => 'tipo', 'value' => 'anual', 'compare' => '='],
        ],
        'cache_results' => false,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ];
    $meta_anual_query = new WP_Query($meta_anual_args);
    if ( $meta_anual_query->have_posts() ) {
        $meta_anual_query->the_post();
        $meta_anual_valor = (float) get_field('meta_prima_de_seguro');
        wp_reset_postdata();
    }

    // MODIFICADO: Se agrega prima_adicional y solicitudes_adicionales a la suma total del dashboard
    $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
    $sql_ventas = $wpdb->prepare(
        "SELECT SUM(prima_anualizada + prima_excedente + prima_adicional) as total_prima, SUM(total_solicitudes + solicitudes_adicionales) as total_solicitudes 
         FROM $tabla_ventas 
         WHERE anio = %d", 
        $current_year
    );
    $resultados_ventas = $wpdb->get_row($sql_ventas);
    $total_produccion_anual_ventas = (float) $resultados_ventas->total_prima;
    $total_solicitudes_anual_ventas = (int) $resultados_ventas->total_solicitudes;

    $porcentaje_anual = 0;
    if ( $meta_anual_valor > 0 ) {
        $porcentaje_anual = ( $total_produccion_anual_ventas / $meta_anual_valor ) * 100;
    }
    $porcentaje_anual_display = min(100, $porcentaje_anual);
    ?>
    <div class="crm-fade-in">
        <h1 class="crm-page-title">Dashboard</h1>
        <p class="crm-page-subtitle">Resumen del estado actual.</p>
        
        <form id="crm-dashboard-filters" class="crm-filters">
            <label for="filtro-mes">Seleccionar Mes:</label>
            <input type="month" id="filtro-mes" name="filtro-mes" value="<?php echo esc_attr($filtro_mes_anio); ?>">
            <button type="submit" class="button-primary">Ver Mes</button>
        </form>
        
        <div class="crm-progreso-widget" style="margin-bottom: 2rem;">
            <div class="crm-progreso-header">
                <h2>Progreso de Meta Mensual (Emisiones)</h2>
                <p>Producción de Emisiones de <?php echo esc_html( date_i18n('F Y', strtotime($filtro_mes_anio.'-01')) ); ?></p>
            </div>
            
            <div class="crm-progreso-stats">
                <div class="stat-card">
                    <div class="stat-card-icon blue">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m-3-2.818l.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.768 0-1.536.219-2.121.659L9 13.182z" /></svg>
                    </div>
                    <div class="stat-card-content">
                        <div class="label">Producción Actual</div>
                        <div class="monto">$<?php echo esc_html( number_format($total_produccion_mes_emisiones, 2) ); ?></div>
                    </div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-card-icon gray">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
                    </div>
                    <div class="stat-card-content">
                        <div class="label">Total Pólizas</div>
                        <div class="monto"><?php echo esc_html( number_format($total_polizas_mes_emisiones) ); ?></div>
                    </div>
                </div>

                <?php if ( $meta_mensual_valor > 0 ) : ?>
                <div class="stat-card">
                    <div class="stat-card-icon green">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                    </div>
                    <div class="stat-card-content">
                        <div class="label">Meta Mensual</div>
                        <div class="monto">$<?php echo esc_html( number_format($meta_mensual_valor, 2) ); ?></div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php if ( $meta_mensual_valor > 0 ) : ?>
                <div class="crm-progreso-barra-container">
                    <div class="crm-progreso-barra-fondo">
                        <div class="crm-progreso-barra-relleno" style="width: <?php echo esc_attr($porcentaje_mensual_display); ?>%;"></div>
                    </div>
                    <p class="crm-progreso-porcentaje"><?php echo esc_html( number_format($porcentaje_mensual, 2) ); ?>% alcanzado</p>
                </div>
            <?php endif; ?>
        </div>

        <div class="crm-progreso-widget">
            <div class="crm-progreso-header">
                <h2>Progreso de Meta Anual (Ventas)</h2>
                <p>Producción de Ventas Acumuladas de <?php echo esc_html( $current_year ); ?></p>
            </div>
            
            <div class="crm-progreso-stats">
                <div class="stat-card">
                    <div class="stat-card-icon blue">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m-3-2.818l.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.768 0-1.536.219-2.121.659L9 13.182z" /></svg>
                    </div>
                    <div class="stat-card-content">
                        <div class="label">Producción Acumulada</div>
                        <div class="monto">$<?php echo esc_html( number_format($total_produccion_anual_ventas, 2) ); ?></div>
                    </div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-card-icon gray">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
                    </div>
                    <div class="stat-card-content">
                        <div class="label">Total Solicitudes</div>
                        <div class="monto"><?php echo esc_html( number_format($total_solicitudes_anual_ventas) ); ?></div>
                    </div>
                </div>

                <?php if ( $meta_anual_valor > 0 ) : ?>
                <div class="stat-card">
                    <div class="stat-card-icon green">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                    </div>
                    <div class="stat-card-content">
                        <div class="label">Meta Anual</div>
                        <div class="monto">$<?php echo esc_html( number_format($meta_anual_valor, 2) ); ?></div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php if ( $meta_anual_valor > 0 ) : ?>
                <div class="crm-progreso-barra-container">
                    <div class="crm-progreso-barra-fondo">
                        <div class="crm-progreso-barra-relleno" style="width: <?php echo esc_attr($porcentaje_anual_display); ?>%;"></div>
                    </div>
                    <p class="crm-progreso-porcentaje"><?php echo esc_html( number_format($porcentaje_anual, 2) ); ?>% alcanzado</p>
                </div>
            <?php endif; ?>
        </div>

    </div>
    <?php
    return ob_get_clean();
}

/**
 * NUEVA FUNCIÓN: Módulo de Bonos y Comisiones
 */
function invertis_crm_get_bonos_content($filters = []) {
    global $wpdb;
    
    // Solo para admins
    if ( ! current_user_can('manage_options') ) {
        return '<div class="crm-no-meta"><p>No tienes permiso para ver esta sección.</p></div>';
    }

    $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
    
    // Valores por defecto
    $filtro_mes_anio = $filters['filtro-mes'] ?? date('Y-m');
    $supervisor_id = isset($filters['supervisor_id']) ? intval($filters['supervisor_id']) : 0;
    $comision_base_pct = isset($filters['comision_base']) ? floatval($filters['comision_base']) : 28.0;
    
    // Variables de cálculo
    $mostrar_resultados = false;
    $prima_elegible_total = 0;
    $porcentaje_objetivo = 0;
    $bono_pct = 0;
    $monto_base = 0;
    $monto_bono = 0;
    $total_pagar = 0;
    $rows_calculados = []; // Ahora será un array asociativo [Dependencia => Total]

    // Lógica de cálculo si se seleccionó un supervisor
    if ( $supervisor_id > 0 ) {
        $mostrar_resultados = true;
        list($anio, $mes) = explode('-', $filtro_mes_anio);
        
        $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
        $tabla_posts = $wpdb->prefix . 'posts';
        
        // Query para obtener ventas del supervisor en el mes, filtrando "Bancario"
        $sql = "SELECT v.*, dep.post_title as dep_nombre 
                FROM $tabla_ventas v
                LEFT JOIN $tabla_posts dep ON v.dependencia_id = dep.ID
                WHERE v.entidad_id = %d 
                AND v.anio = %d 
                AND v.mes = %d
                AND dep.post_title NOT LIKE '%Bancario%'"; // Exclusión de bancarios
                
        $ventas = $wpdb->get_results($wpdb->prepare($sql, $supervisor_id, $anio, $mes));
        
        foreach ($ventas as $venta) {
            // Regla Actualizada: Solo sumar Prima Anualizada (ignorar excedente y adicional)
            $prima_row = floatval($venta->prima_anualizada);
            $prima_elegible_total += $prima_row;
            
            // Agrupación por dependencia
            $dep_nombre = $venta->dep_nombre;
            if (!isset($rows_calculados[$dep_nombre])) {
                $rows_calculados[$dep_nombre] = 0.0;
            }
            $rows_calculados[$dep_nombre] += $prima_row;
        }
        
        // Lógica de Tiers (Bonos)
        if ( $prima_elegible_total > 800000 ) {
            $porcentaje_objetivo = 35.0;
        } elseif ( $prima_elegible_total > 650000 ) {
            $porcentaje_objetivo = 32.0;
        } else {
            $porcentaje_objetivo = $comision_base_pct; // No hay bono, se queda en base
        }
        
        // Cálculos Finales
        $monto_base = $prima_elegible_total * ($comision_base_pct / 100);
        $bono_pct = max(0, $porcentaje_objetivo - $comision_base_pct);
        $monto_bono = $prima_elegible_total * ($bono_pct / 100);
        
        // Regla Actualizada: La comisión base ya se pagó, el total a pagar es solo el bono
        $total_pagar = $monto_bono;
    }

    ob_start();
    ?>
    <div class="crm-fade-in">
        <h1 class="crm-page-title">Bonos y Comisiones</h1>
        <p class="crm-page-subtitle">Cálculo de comisiones mensuales para supervisores.</p>
        
        <!-- Formulario de Filtro -->
        <form class="crm-filters" style="margin-bottom: 2rem;">
            <input type="hidden" name="page" value="bonos-comisiones">
            
            <div class="crm-filter-group">
                <label for="filtro-mes">Mes:</label>
                <input type="month" id="filtro-mes" name="filtro-mes" value="<?php echo esc_attr($filtro_mes_anio); ?>">
            </div>
            
            <div class="crm-filter-group">
                <label for="supervisor_id">Supervisor:</label>
                <select id="supervisor_id" name="supervisor_id" required>
                    <option value="">-- Seleccione Supervisor --</option>
                    <?php foreach ($supervisiones as $sup) : ?>
                        <option value="<?php echo esc_attr($sup->ID); ?>" <?php selected($supervisor_id, $sup->ID); ?>>
                            <?php echo esc_html($sup->post_title); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="crm-filter-group">
                <label for="comision_base">Comisión Base (%):</label>
                <input type="number" id="comision_base" name="comision_base" value="<?php echo esc_attr($comision_base_pct); ?>" min="0" max="100" step="0.1">
            </div>
            
            <div class="crm-filters-buttons">
                <button type="submit" class="button-primary">Calcular</button>
            </div>
        </form>
        
        <?php if ( $mostrar_resultados ) : ?>
            <div class="crm-progreso-widget">
                <div class="crm-progreso-header">
                    <h2>Resultados del Cálculo</h2>
                    <p>Periodo: <?php echo esc_html($filtro_mes_anio); ?> | Supervisor ID: <?php echo esc_html($supervisor_id); ?></p>
                </div>
                
                <div style="padding: 1.5rem;">
                    <table class="tabla-bonos">
                        <tr>
                            <th>Concepto</th>
                            <th>Valor</th>
                            <th>Detalle</th>
                        </tr>
                        <tr>
                            <td>Prima Elegible Total</td>
                            <td class="monto">$<?php echo number_format($prima_elegible_total, 2); ?></td>
                            <td class="text-sm text-gray-500">Suma solo de Prima de Seguro (Excluye Bancario, Excedente y Adicional)</td>
                        </tr>
                        <tr>
                            <td>Comisión Base (Pagada)</td>
                            <td class="monto" style="color: #9ca3af;">$<?php echo number_format($monto_base, 2); ?></td>
                            <td class="text-sm text-gray-500"><?php echo $comision_base_pct; ?>% (Ya pagado)</td>
                        </tr>
                        <tr style="background-color: #f0fdf4;">
                            <td>Bono Adicional</td>
                            <td class="monto <?php echo ($monto_bono > 0) ? 'bono-success' : 'bono-neutral'; ?>">
                                +$<?php echo number_format($monto_bono, 2); ?>
                            </td>
                            <td class="text-sm">
                                <?php if ($monto_bono > 0): ?>
                                    <span class="text-green-600 font-bold">¡Meta Alcanzada!</span> (+<?php echo $bono_pct; ?>%)
                                <?php else: ?>
                                    <span class="text-gray-500">No alcanzó meta para bono.</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr style="border-top: 2px solid #374151; background-color: #f9fafb;">
                            <td style="font-weight: bold; font-size: 1.1em;">TOTAL A PAGAR</td>
                            <td class="monto" style="font-weight: bold; font-size: 1.2em; color: #111827;">
                                $<?php echo number_format($total_pagar, 2); ?>
                            </td>
                            <td class="text-sm font-bold">
                                Tasa Efectiva Objetivo: <?php echo $porcentaje_objetivo; ?>%
                            </td>
                        </tr>
                    </table>
                    
                    <div style="margin-top: 20px;">
                        <h4 class="font-bold text-gray-700">Desglose de Totales por Dependencia:</h4>
                        <ul class="list-disc pl-5 mt-2 text-sm text-gray-600">
                            <?php if (empty($rows_calculados)): ?>
                                <li>No hay ventas computables para este periodo.</li>
                            <?php else: ?>
                                <?php foreach($rows_calculados as $nombre => $total): ?>
                                    <li><strong><?php echo esc_html($nombre); ?>:</strong> $<?php echo number_format($total, 2); ?></li>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </ul>
                    </div>
                </div>
            </div>
        <?php elseif ( isset($filters['supervisor_id']) ) : ?>
            <div class="crm-no-meta">
                <p>Por favor seleccione un supervisor para realizar el cálculo.</p>
            </div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * Función de contenido: Formulario de Emisión
 */
function invertis_crm_get_emision_form() {
    if ( ! function_exists('get_field') ) {
        return '<div class="crm-no-meta"><p><strong>Error:</strong> El plugin "Advanced Custom Fields (ACF)" es necesario y no está activo.</p></div>';
    }
    
    ob_start();
    
    $entidades_options = [];
    $user_id = get_current_user_id();

    if ( current_user_can('manage_options') ) {
        $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
        $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
        $entidades_options['Agentes'] = $agentes;
        $entidades_options['Supervisiones'] = $supervisiones;
    } else {
        $asignaciones = get_field('asignaciones_del_crm', 'user_' . $user_id);
        if ( ! empty($asignaciones) ) {
            $agentes = []; $supervisiones = [];
            foreach ($asignaciones as $post) {
                if ($post->post_type == 'agente') $agentes[] = $post;
                if ($post->post_type == 'supervision') $supervisiones[] = $post;
            }
            if (!empty($agentes)) $entidades_options['Mis Agentes'] = $agentes;
            if (!empty($supervisiones)) $entidades_options['Mis Supervisiones'] = $supervisiones;
        }
    }
    $dependencias = get_posts(['post_type' => 'dependencia', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
    ?>
    <div class="crm-fade-in">
        <h1 class="crm-page-title">Registro de Emisión</h1>
        <p class="crm-page-subtitle">Registra la producción mensual por dependencia.</p>
        
        <form method="POST" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="form-container">
            <input type="hidden" name="action" value="invertis_crm_guardar_emision">
            
            <!-- CAMBIO: Redirigir al Menú Principal después de guardar -->
            <input type="hidden" name="crm_redirect_url" value="<?php echo esc_url( home_url('/app#main-menu') ); ?>">
            
            <?php wp_nonce_field( 'invertis_crm_emision_nonce', 'invertis_crm_emision_nonce_field' ); ?>

            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="emision-entidad">Agente / Supervisión</label></th>
                        <td>
                            <select id="emision-entidad" name="emision_entidad_id" required class="regular-text" style="width: 100%;">
                                <option value="">-- Seleccione una entidad --</option>
                                <?php if ( empty($entidades_options) ) : ?>
                                    <option value="" disabled>No tiene entidades asignadas.</option>
                                <?php else : ?>
                                    <?php foreach ( $entidades_options as $label => $posts ) : ?>
                                        <optgroup label="<?php echo esc_attr($label); ?>">
                                            <?php foreach ( $posts as $post ) : ?>
                                                <option value="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($post->post_title); ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="emision-mes">Mes</label></th>
                        <td>
                            <input type="month" id="emision-mes" name="emision_mes" required class="regular-text" value="<?php echo date('Y-m'); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="emision-semana-del-mes">Semana del Mes</label></th>
                        <td>
                            <select id="emision-semana-del-mes" name="emision_semana_del_mes" required>
                                <option value="">-- Seleccione --</option>
                                <option value="1">Semana 1</option>
                                <option value="2">Semana 2</option>
                                <option value="3">Semana 3</option>
                                <option value="4">Semana 4</option>
                                <option value="5">Semana 5</option>
                            </select>
                        </td>
                    </tr>
                </tbody>
            </table>

            <h3 class="form-section-header">Registros por Dependencia</h3>
            <div id="emision-rows-container">
            </div>
            
            <button type="button" id="add-emision-row" class="button add-row-btn">
                <span class="dashicons dashicons-plus-alt2"></span> Añadir Dependencia
            </button>
            <hr>
            <?php submit_button( 'Guardar Registros de Emisión' ); ?>
        </form>
    </div>

    <template id="emision-row-template">
        <div class="dependencia-row">
            <div>
                <label>Dependencia</label>
                <select name="dependencias[]" required class="dependencia-select">
                    <option value="">-- Seleccione --</option>
                    <?php if ( ! empty($dependencias) ) : foreach ($dependencias as $dep) : ?>
                        <option value="<?php echo esc_attr($dep->ID); ?>"><?php echo esc_html($dep->post_title); ?></option>
                    <?php endforeach; endif; ?>
                </select>
            </div>
            <div>
                <label>Pólizas</label>
                <input type="number" name="polizas[]" min="0" required placeholder="Pólizas">
            </div>
            <div>
                <label>Prima de Seguro</label>
                <input type="number" name="prima_anualizada[]" min="0" step="0.01" required placeholder="Prima de Seguro">
            </div>
            <div>
                <label>Prima Excedente</label>
                <input type="number" name="prima_excedente[]" min="0" step="0.01" required placeholder="Prima Excedente">
            </div>
            <button type="button" class="remove-row-btn" onclick="this.parentElement.remove()">&times;</button>
        </div>
    </template>
    <?php
    return ob_get_clean();
}

/**
 * Función de contenido: Formulario de Ventas
 */
function invertis_crm_get_ventas_form() {
    if ( ! function_exists('get_field') ) {
        return '<div class="crm-no-meta"><p><strong>Error:</strong> El plugin "Advanced Custom Fields (ACF)" es necesario y no está activo.</p></div>';
    }
    
    ob_start();

    $entidades_options = [];
    $user_id = get_current_user_id();

    if ( current_user_can('manage_options') ) {
        $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
        $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
        $entidades_options['Agentes'] = $agentes;
        $entidades_options['Supervisiones'] = $supervisiones;
    } else {
        $asignaciones = get_field('asignaciones_del_crm', 'user_' . $user_id);
        if ( ! empty($asignaciones) ) {
            $agentes = []; $supervisiones = [];
            foreach ($asignaciones as $post) {
                if ($post->post_type == 'agente') $agentes[] = $post;
                if ($post->post_type == 'supervision') $supervisiones[] = $post;
            }
            if (!empty($agentes)) $entidades_options['Mis Agentes'] = $agentes;
            if (!empty($supervisiones)) $entidades_options['Mis Supervisiones'] = $supervisiones;
        }
    }
    $dependencias = get_posts(['post_type' => 'dependencia', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
    ?>
    <style>
        /* Modificado: Grid de 7 columnas para incluir Solicitudes Adicionales */
        .dependencia-row-ventas { display: grid; grid-template-columns: 2fr 0.8fr 0.8fr 1fr 1fr 1fr auto; gap: 10px; align-items: center; padding: 10px; border-bottom: 1px solid #f0f0f0; }
        .dependencia-row-ventas:last-child { border-bottom: 0; }
        .dependencia-row-ventas label { display: none; }
        .dependencia-row-ventas input, .dependencia-row-ventas select { width: 100%; }
    </style>
    <div class="crm-fade-in">
        <h1 class="crm-page-title">Registro de Ventas Mensuales</h1>
        <p class="crm-page-subtitle">Registra los datos consolidados del mes.</p>

        <form method="POST" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="form-container">
            <input type="hidden" name="action" value="invertis_crm_guardar_ventas">
            
            <input type="hidden" name="crm_redirect_url" value="<?php echo esc_url( home_url('/app#main-menu') ); ?>">
            
            <?php wp_nonce_field( 'invertis_crm_ventas_nonce', 'invertis_crm_ventas_nonce_field' ); ?>

            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="ventas-entidad">Agente / Supervisión</label></th>
                        <td>
                            <select id="ventas-entidad" name="ventas_entidad_id" required class="regular-text" style="width: 100%;">
                                <option value="">-- Seleccione una entidad --</option>
                                <?php if ( empty($entidades_options) ) : ?>
                                    <option value="" disabled>No tiene entidades asignadas.</option>
                                <?php else : ?>
                                    <?php foreach ( $entidades_options as $label => $posts ) : ?>
                                        <optgroup label="<?php echo esc_attr($label); ?>">
                                            <?php foreach ( $posts as $post ) : ?>
                                                <option value="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($post->post_title); ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ventas-mes">Mes</label></th>
                        <td>
                            <input type="month" id="ventas-mes" name="ventas_mes" required class="regular-text" value="<?php echo date('Y-m'); ?>">
                        </td>
                    </tr>
                </tbody>
            </table>

            <h3 class="form-section-header">Datos Consolidados por Dependencia</h3>
            <div id="ventas-rows-container">
            </div>
            
            <button type="button" id="add-ventas-row" class="button add-row-btn">
                <span class="dashicons dashicons-plus-alt2"></span> Añadir Dependencia
            </button>
            <hr>
            <?php submit_button( 'Guardar Registros de Ventas' ); ?>
        </form>
    </div>

    <template id="ventas-row-template">
        <div class="dependencia-row-ventas">
            <div>
                <label>Dependencia</label>
                <select name="dependencias[]" required class="dependencia-select">
                    <option value="">-- Seleccione --</option>
                    <?php if ( ! empty($dependencias) ) : foreach ($dependencias as $dep) : ?>
                        <option value="<?php echo esc_attr($dep->ID); ?>"><?php echo esc_html($dep->post_title); ?></option>
                    <?php endforeach; endif; ?>
                </select>
            </div>
            <div>
                <label>Total Solicitudes</label>
                <input type="number" name="solicitudes[]" min="0" required placeholder="Total Solicitudes">
            </div>
            <!-- Nuevo Campo Solicitudes Adicionales -->
            <div>
                <label>Solicitudes Adicionales</label>
                <input type="number" name="solicitudes_adicionales[]" min="0" placeholder="Sol. Adic (Nuevo)">
            </div>
            <div>
                <label>Prima de Seguro</label>
                <input type="number" name="prima_anualizada[]" min="0" step="0.01" required placeholder="Prima de Seguro">
            </div>
            <div>
                <label>Prima Excedente</label>
                <input type="number" name="prima_excedente[]" min="0" step="0.01" required placeholder="Prima Excedente">
            </div>
            <!-- Campo Prima Adicional -->
            <div>
                <label>Prima Adicional</label>
                <input type="number" name="prima_adicional[]" min="0" step="0.01" placeholder="Prima Adicional">
            </div>
            <button type="button" class="remove-row-btn" onclick="this.parentElement.remove()">&times;</button>
        </div>
    </template>
    <?php
    return ob_get_clean();
}

/**
 * Función de contenido: Formulario de Ventas Semanal
 */
function invertis_crm_get_ventas_semanal_form() {
    if ( ! function_exists('get_field') ) {
        return '<div class="crm-no-meta"><p><strong>Error:</strong> El plugin "Advanced Custom Fields (ACF)" es necesario y no está activo.</p></div>';
    }
    
    ob_start();
    
    $entidades_options = [];
    $user_id = get_current_user_id();

    if ( current_user_can('manage_options') ) {
        $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
        $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
        $entidades_options['Agentes'] = $agentes;
        $entidades_options['Supervisiones'] = $supervisiones;
    } else {
        $asignaciones = get_field('asignaciones_del_crm', 'user_' . $user_id);
        if ( ! empty($asignaciones) ) {
            $agentes = []; $supervisiones = [];
            foreach ($asignaciones as $post) {
                if ($post->post_type == 'agente') $agentes[] = $post;
                if ($post->post_type == 'supervision') $supervisiones[] = $post;
            }
            if (!empty($agentes)) $entidades_options['Mis Agentes'] = $agentes;
            if (!empty($supervisiones)) $entidades_options['Mis Supervisiones'] = $supervisiones;
        }
    }
    $dependencias = get_posts(['post_type' => 'dependencia', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']);
    ?>
    <div class="crm-fade-in">
        <h1 class="crm-page-title">Registro de Ventas Semanal</h1>
        <p class="crm-page-subtitle">Registra las ventas de la semana por dependencia.</p>
        
        <form method="POST" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="form-container">
            <input type="hidden" name="action" value="invertis_crm_guardar_ventas_semanal">
            
            <!-- CAMBIO: Redirigir al Menú Principal después de guardar -->
            <input type="hidden" name="crm_redirect_url" value="<?php echo esc_url( home_url('/app#main-menu') ); ?>">
            
            <?php wp_nonce_field( 'invertis_crm_ventas_semanal_nonce', 'invertis_crm_ventas_semanal_nonce_field' ); ?>

            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="ventas-entidad">Agente / Supervisión</label></th>
                        <td>
                            <select id="ventas-entidad" name="ventas_entidad_id" required class="regular-text" style="width: 100%;">
                                <option value="">-- Seleccione una entidad --</option>
                                <?php if ( empty($entidades_options) ) : ?>
                                    <option value="" disabled>No tiene entidades asignadas.</option>
                                <?php else : ?>
                                    <?php foreach ( $entidades_options as $label => $posts ) : ?>
                                        <optgroup label="<?php echo esc_attr($label); ?>">
                                            <?php foreach ( $posts as $post ) : ?>
                                                <option value="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($post->post_title); ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ventas-mes">Mes</label></th>
                        <td>
                            <input type="month" id="ventas-mes" name="ventas_mes" required class="regular-text" value="<?php echo date('Y-m'); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ventas-semana-del-mes">Semana del Mes</label></th>
                        <td>
                            <select id="ventas-semana-del-mes" name="ventas_semana_del_mes" required>
                                <option value="">-- Seleccione --</option>
                                <option value="1">Semana 1</option>
                                <option value="2">Semana 2</option>
                                <option value="3">Semana 3</option>
                                <option value="4">Semana 4</option>
                                <option value="5">Semana 5</option>
                            </select>
                        </td>
                    </tr>
                </tbody>
            </table>

            <h3 class="form-section-header">Registros por Dependencia</h3>
            <div id="ventas-semanal-rows-container">
            </div>
            
            <button type="button" id="add-ventas-semanal-row" class="button add-row-btn">
                <span class="dashicons dashicons-plus-alt2"></span> Añadir Dependencia
            </button>
            <hr>
            <?php submit_button( 'Guardar Registros de Ventas Semanal' ); ?>
        </form>
    </div>

    <template id="ventas-semanal-row-template">
        <div class="dependencia-row-ventas-semanal">
            <div>
                <label>Dependencia</label>
                <select name="dependencias[]" required class="dependencia-select">
                    <option value="">-- Seleccione --</option>
                    <?php if ( ! empty($dependencias) ) : foreach ($dependencias as $dep) : ?>
                        <option value="<?php echo esc_attr($dep->ID); ?>"><?php echo esc_html($dep->post_title); ?></option>
                    <?php endforeach; endif; ?>
                </select>
            </div>
            <div>
                <label>Pólizas</label>
                <input type="number" name="polizas[]" min="0" required placeholder="Pólizas">
            </div>
            <div>
                <label>Prima de Seguro</label>
                <input type="number" name="prima_anualizada[]" min="0" step="0.01" required placeholder="Prima de Seguro">
            </div>
            <div>
                <label>Prima Excedente</label>
                <input type="number" name="prima_excedente[]" min="0" step="0.01" required placeholder="Prima Excedente">
            </div>
            <button type="button" class="remove-row-btn" onclick="this.parentElement.remove()">&times;</button>
        </div>
    </template>
    <?php
    return ob_get_clean();
}


// --- MANEJADORES DE FORMULARIOS (PROCESAMIENTO) ---

/**
 * CÓDIGO PARA PROCESAR EL FORMULARIO DE EMISIÓN
 */
function invertis_crm_handle_emision_form_submission() {
    $nonce = isset( $_POST['invertis_crm_emision_nonce_field'] )
        ? sanitize_text_field( wp_unslash( $_POST['invertis_crm_emision_nonce_field'] ) )
        : '';

    if ( ! $nonce || ! wp_verify_nonce( $nonce, 'invertis_crm_emision_nonce' ) ) {
        wp_die( 'Error de seguridad.' );
    }
    if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
        wp_die( 'No tienes permisos para realizar esta acción.' );
    }

    global $wpdb;
    $tabla_emision = $wpdb->prefix . 'emision_semanal';
    $usuario_id    = get_current_user_id();

    $entidad_id   = isset( $_POST['emision_entidad_id'] ) ? absint( wp_unslash( $_POST['emision_entidad_id'] ) ) : 0;
    $mes_input    = isset( $_POST['emision_mes'] ) ? sanitize_text_field( wp_unslash( $_POST['emision_mes'] ) ) : '';
    [ $anio, $mes ] = invertis_crm_parse_year_month( $mes_input );
    $semana_del_mes = isset( $_POST['emision_semana_del_mes'] ) ? invertis_crm_validate_week( wp_unslash( $_POST['emision_semana_del_mes'] ) ) : 0;

    // Seguridad: evita que un usuario altere el ID de entidad desde el front.
    if ( ! invertis_crm_user_can_access_entity( $usuario_id, $entidad_id ) ) {
        wp_die( 'No tienes permisos para registrar datos para esta entidad.' );
    }

    $dependencias       = isset( $_POST['dependencias'] ) ? (array) wp_unslash( $_POST['dependencias'] ) : [];
    $polizas            = isset( $_POST['polizas'] ) ? (array) wp_unslash( $_POST['polizas'] ) : [];
    $primas_anualizadas = isset( $_POST['prima_anualizada'] ) ? (array) wp_unslash( $_POST['prima_anualizada'] ) : [];
    $primas_excedentes  = isset( $_POST['prima_excedente'] ) ? (array) wp_unslash( $_POST['prima_excedente'] ) : [];

    $rows = min( count( $dependencias ), count( $polizas ), count( $primas_anualizadas ), count( $primas_excedentes ) );
    $rows = min( $rows, 1000 ); // límite razonable por envío

    $registros_exitosos = 0;

    if ( $entidad_id > 0 && $anio > 0 && $mes > 0 && $semana_del_mes > 0 && $rows > 0 ) {
        for ( $i = 0; $i < $rows; $i++ ) {
            $dependencia_id    = absint( $dependencias[ $i ] ?? 0 );
            $cantidad_polizas  = max( 0, absint( $polizas[ $i ] ?? 0 ) );
            $prima_anualizada  = max( 0, (float) ( $primas_anualizadas[ $i ] ?? 0 ) );
            $prima_excedente   = max( 0, (float) ( $primas_excedentes[ $i ] ?? 0 ) );

            // Valida dependencia para evitar inserts con IDs inválidos o de otro post_type.
            if ( ! invertis_crm_validate_post_id( $dependencia_id, [ 'dependencia' ] ) ) {
                continue;
            }

            $inserted = $wpdb->insert(
                $tabla_emision,
                [
                    'registrado_por_usuario_id' => $usuario_id,
                    'entidad_id'                => $entidad_id,
                    'dependencia_id'            => $dependencia_id,
                    'anio'                      => $anio,
                    'mes'                       => $mes,
                    'semana'                    => $semana_del_mes,
                    'cantidad_polizas'          => $cantidad_polizas,
                    'prima_anualizada'          => $prima_anualizada,
                    'prima_excedente'           => $prima_excedente,
                    'fecha_registro'            => current_time( 'mysql' ),
                ],
                [ '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%s' ]
            );

            if ( false !== $inserted ) {
                $registros_exitosos++;
            }
        }
    }

    $fallback     = home_url( INVERTIS_CRM_APP_PATH );
    $redirect_url = isset( $_POST['crm_redirect_url'] )
        ? invertis_crm_sanitize_redirect_url( $_POST['crm_redirect_url'], $fallback )
        : $fallback;

    $redirect_url = add_query_arg(
        'message',
        ( $registros_exitosos > 0 ) ? 'success-emision' : 'error-emision',
        $redirect_url
    );

    // Correo de confirmación (HTML)
    $user_info   = get_userdata( $usuario_id );
    $user_email  = $user_info ? $user_info->user_email : '';
    $entidad_nombre = $entidad_id ? get_the_title( $entidad_id ) : '';

    if ( $user_email && $registros_exitosos > 0 ) {
        $asunto = 'Confirmación de Registro de Emisión';
        $cuerpo_correo  = '<p>Hola ' . esc_html( $user_info->display_name ) . ',</p>';
        $cuerpo_correo .= '<p>Has registrado exitosamente ' . (int) $registros_exitosos . ' entrada(s) de emisión para <strong>' . esc_html( $entidad_nombre ) . '</strong>.</p>';
        $cuerpo_correo .= '<p><strong>Período:</strong> Mes ' . (int) $mes . ', Semana ' . (int) $semana_del_mes . ', Año ' . (int) $anio . '</p>';
        $cuerpo_correo .= '<p>Si algún dato es incorrecto, por favor contacta a un administrador.</p>';

        $cabeceras = [ 'Content-Type: text/html; charset=UTF-8' ];
        wp_mail( $user_email, $asunto, wp_kses_post( $cuerpo_correo ), $cabeceras );
    }

    wp_safe_redirect( $redirect_url );
    exit;
}
add_action( 'admin_post_invertis_crm_guardar_emision', 'invertis_crm_handle_emision_form_submission' );


/**
 * CÓDIGO PARA PROCESAR EL FORMULARIO DE VENTAS
 */
function invertis_crm_handle_ventas_form_submission() {
    $nonce = isset( $_POST['invertis_crm_ventas_nonce_field'] )
        ? sanitize_text_field( wp_unslash( $_POST['invertis_crm_ventas_nonce_field'] ) )
        : '';

    if ( ! $nonce || ! wp_verify_nonce( $nonce, 'invertis_crm_ventas_nonce' ) ) {
        wp_die( 'Error de seguridad.' );
    }
    if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
        wp_die( 'No tienes permisos para realizar esta acción.' );
    }

    global $wpdb;
    $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
    $usuario_id   = get_current_user_id();

    $entidad_id   = isset( $_POST['ventas_entidad_id'] ) ? absint( wp_unslash( $_POST['ventas_entidad_id'] ) ) : 0;
    $mes_input    = isset( $_POST['ventas_mes'] ) ? sanitize_text_field( wp_unslash( $_POST['ventas_mes'] ) ) : '';
    [ $anio, $mes ] = invertis_crm_parse_year_month( $mes_input );

    // Seguridad: evita que un usuario altere el ID de entidad desde el front.
    if ( ! invertis_crm_user_can_access_entity( $usuario_id, $entidad_id ) ) {
        wp_die( 'No tienes permisos para registrar datos para esta entidad.' );
    }

    $dependencias          = isset( $_POST['dependencias'] ) ? (array) wp_unslash( $_POST['dependencias'] ) : [];
    $solicitudes           = isset( $_POST['solicitudes'] ) ? (array) wp_unslash( $_POST['solicitudes'] ) : [];
    $primas_anualizadas    = isset( $_POST['prima_anualizada'] ) ? (array) wp_unslash( $_POST['prima_anualizada'] ) : [];
    $primas_excedentes     = isset( $_POST['prima_excedente'] ) ? (array) wp_unslash( $_POST['prima_excedente'] ) : [];
    $primas_adicionales    = isset( $_POST['prima_adicional'] ) ? (array) wp_unslash( $_POST['prima_adicional'] ) : [];
    $solicitudes_adicionales = isset( $_POST['solicitudes_adicionales'] ) ? (array) wp_unslash( $_POST['solicitudes_adicionales'] ) : [];

    $rows = min( count( $dependencias ), count( $solicitudes ), count( $primas_anualizadas ), count( $primas_excedentes ) );
    $rows = min( $rows, 1000 );

    $registros_exitosos = 0;

    if ( $entidad_id > 0 && $anio > 0 && $mes > 0 && $rows > 0 ) {
        for ( $i = 0; $i < $rows; $i++ ) {
            $dependencia_id   = absint( $dependencias[ $i ] ?? 0 );
            $total_solicitudes = max( 0, absint( $solicitudes[ $i ] ?? 0 ) );
            $solicitudes_adic = max( 0, absint( $solicitudes_adicionales[ $i ] ?? 0 ) );

            $prima_anualizada = max( 0, (float) ( $primas_anualizadas[ $i ] ?? 0 ) );
            $prima_excedente  = max( 0, (float) ( $primas_excedentes[ $i ] ?? 0 ) );
            $prima_adicional  = max( 0, (float) ( $primas_adicionales[ $i ] ?? 0 ) );

            if ( ! invertis_crm_validate_post_id( $dependencia_id, [ 'dependencia' ] ) ) {
                continue;
            }

            $inserted = $wpdb->insert(
                $tabla_ventas,
                [
                    'registrado_por_usuario_id' => $usuario_id,
                    'entidad_id'                => $entidad_id,
                    'dependencia_id'            => $dependencia_id,
                    'anio'                      => $anio,
                    'mes'                       => $mes,
                    'total_solicitudes'         => $total_solicitudes,
                    'solicitudes_adicionales'   => $solicitudes_adic,
                    'prima_anualizada'          => $prima_anualizada,
                    'prima_excedente'           => $prima_excedente,
                    'prima_adicional'           => $prima_adicional,
                    'fecha_registro'            => current_time( 'mysql' ),
                ],
                [ '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%f', '%s' ]
            );

            if ( false !== $inserted ) {
                $registros_exitosos++;
            }
        }
    }

    $fallback     = home_url( INVERTIS_CRM_APP_PATH );
    $redirect_url = isset( $_POST['crm_redirect_url'] )
        ? invertis_crm_sanitize_redirect_url( $_POST['crm_redirect_url'], $fallback )
        : $fallback;

    $redirect_url = add_query_arg(
        'message',
        ( $registros_exitosos > 0 ) ? 'success-ventas' : 'error-ventas',
        $redirect_url
    );

    // Correo de confirmación (HTML)
    $user_info      = get_userdata( $usuario_id );
    $user_email     = $user_info ? $user_info->user_email : '';
    $entidad_nombre = $entidad_id ? get_the_title( $entidad_id ) : '';

    if ( $user_email && $registros_exitosos > 0 ) {
        $asunto = 'Confirmación de Registro de Ventas Mensuales';
        $cuerpo_correo  = '<p>Hola ' . esc_html( $user_info->display_name ) . ',</p>';
        $cuerpo_correo .= '<p>Has registrado exitosamente ' . (int) $registros_exitosos . ' entrada(s) de ventas mensuales para <strong>' . esc_html( $entidad_nombre ) . '</strong>.</p>';
        $cuerpo_correo .= '<p><strong>Período:</strong> Mes ' . (int) $mes . ', Año ' . (int) $anio . '</p>';
        $cuerpo_correo .= '<p><strong>Resumen de registros:</strong></p><ul>';

        for ( $i = 0; $i < $rows; $i++ ) {
            $dep_id = absint( $dependencias[ $i ] ?? 0 );
            if ( ! $dep_id ) {
                continue;
            }
            $cuerpo_correo .= '<li><strong>' . esc_html( get_the_title( $dep_id ) ) . ':</strong> ';
            $cuerpo_correo .= 'Solicitudes: ' . max( 0, absint( $solicitudes[ $i ] ?? 0 ) ) . ', ';
            $cuerpo_correo .= 'Prima: $' . number_format( max( 0, (float) ( $primas_anualizadas[ $i ] ?? 0 ) ), 2 ) . ', ';
            $cuerpo_correo .= 'Excedente: $' . number_format( max( 0, (float) ( $primas_excedentes[ $i ] ?? 0 ) ), 2 ) . ', ';
            $cuerpo_correo .= 'Adicional (Prima): $' . number_format( max( 0, (float) ( $primas_adicionales[ $i ] ?? 0 ) ), 2 ) . ', ';
            $cuerpo_correo .= 'Adicional (Solicitudes): ' . max( 0, absint( $solicitudes_adicionales[ $i ] ?? 0 ) ) . '</li>';
        }

        $cuerpo_correo .= '</ul><p>Si algún dato es incorrecto, por favor contacta a un administrador.</p>';

        $cabeceras = [ 'Content-Type: text/html; charset=UTF-8' ];
        wp_mail( $user_email, $asunto, wp_kses_post( $cuerpo_correo ), $cabeceras );
    }

    wp_safe_redirect( $redirect_url );
    exit;
}
add_action( 'admin_post_invertis_crm_guardar_ventas', 'invertis_crm_handle_ventas_form_submission' );

/**
 * CÓDIGO PARA PROCESAR EL FORMULARIO DE VENTAS SEMANAL
 */
function invertis_crm_handle_ventas_semanal_form_submission() {
    $nonce = isset( $_POST['invertis_crm_ventas_semanal_nonce_field'] )
        ? sanitize_text_field( wp_unslash( $_POST['invertis_crm_ventas_semanal_nonce_field'] ) )
        : '';

    if ( ! $nonce || ! wp_verify_nonce( $nonce, 'invertis_crm_ventas_semanal_nonce' ) ) {
        wp_die( 'Error de seguridad.' );
    }
    if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
        wp_die( 'No tienes permisos para realizar esta acción.' );
    }

    global $wpdb;
    $tabla_ventas_semanal = $wpdb->prefix . 'ventas_semanal';
    $usuario_id           = get_current_user_id();

    $entidad_id   = isset( $_POST['ventas_entidad_id'] ) ? absint( wp_unslash( $_POST['ventas_entidad_id'] ) ) : 0;
    $mes_input    = isset( $_POST['ventas_mes'] ) ? sanitize_text_field( wp_unslash( $_POST['ventas_mes'] ) ) : '';
    [ $anio, $mes ] = invertis_crm_parse_year_month( $mes_input );
    $semana_del_mes = isset( $_POST['ventas_semana_del_mes'] ) ? invertis_crm_validate_week( wp_unslash( $_POST['ventas_semana_del_mes'] ) ) : 0;

    if ( ! invertis_crm_user_can_access_entity( $usuario_id, $entidad_id ) ) {
        wp_die( 'No tienes permisos para registrar datos para esta entidad.' );
    }

    $dependencias       = isset( $_POST['dependencias'] ) ? (array) wp_unslash( $_POST['dependencias'] ) : [];
    $polizas            = isset( $_POST['polizas'] ) ? (array) wp_unslash( $_POST['polizas'] ) : [];
    $primas_anualizadas = isset( $_POST['prima_anualizada'] ) ? (array) wp_unslash( $_POST['prima_anualizada'] ) : [];
    $primas_excedentes  = isset( $_POST['prima_excedente'] ) ? (array) wp_unslash( $_POST['prima_excedente'] ) : [];

    $rows = min( count( $dependencias ), count( $polizas ), count( $primas_anualizadas ), count( $primas_excedentes ) );
    $rows = min( $rows, 1000 );

    $registros_exitosos = 0;

    if ( $entidad_id > 0 && $anio > 0 && $mes > 0 && $semana_del_mes > 0 && $rows > 0 ) {
        for ( $i = 0; $i < $rows; $i++ ) {
            $dependencia_id   = absint( $dependencias[ $i ] ?? 0 );
            $cantidad_polizas = max( 0, absint( $polizas[ $i ] ?? 0 ) );
            $prima_anualizada = max( 0, (float) ( $primas_anualizadas[ $i ] ?? 0 ) );
            $prima_excedente  = max( 0, (float) ( $primas_excedentes[ $i ] ?? 0 ) );

            if ( ! invertis_crm_validate_post_id( $dependencia_id, [ 'dependencia' ] ) ) {
                continue;
            }

            $inserted = $wpdb->insert(
                $tabla_ventas_semanal,
                [
                    'registrado_por_usuario_id' => $usuario_id,
                    'entidad_id'                => $entidad_id,
                    'dependencia_id'            => $dependencia_id,
                    'anio'                      => $anio,
                    'mes'                       => $mes,
                    'semana'                    => $semana_del_mes,
                    'cantidad_polizas'          => $cantidad_polizas,
                    'prima_anualizada'          => $prima_anualizada,
                    'prima_excedente'           => $prima_excedente,
                    'fecha_registro'            => current_time( 'mysql' ),
                ],
                [ '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%s' ]
            );

            if ( false !== $inserted ) {
                $registros_exitosos++;
            }
        }
    }

    $fallback     = home_url( INVERTIS_CRM_APP_PATH );
    $redirect_url = isset( $_POST['crm_redirect_url'] )
        ? invertis_crm_sanitize_redirect_url( $_POST['crm_redirect_url'], $fallback )
        : $fallback;

    $redirect_url = add_query_arg(
        'message',
        ( $registros_exitosos > 0 ) ? 'success-ventas-semanal' : 'error-ventas-semanal',
        $redirect_url
    );

    // Correo de confirmación (HTML)
    $user_info      = get_userdata( $usuario_id );
    $user_email     = $user_info ? $user_info->user_email : '';
    $entidad_nombre = $entidad_id ? get_the_title( $entidad_id ) : '';

    if ( $user_email && $registros_exitosos > 0 ) {
        $asunto = 'Confirmación de Registro de Ventas Semanal';
        $cuerpo_correo  = '<p>Hola ' . esc_html( $user_info->display_name ) . ',</p>';
        $cuerpo_correo .= '<p>Has registrado exitosamente ' . (int) $registros_exitosos . ' entrada(s) de ventas semanal para <strong>' . esc_html( $entidad_nombre ) . '</strong>.</p>';
        $cuerpo_correo .= '<p><strong>Período:</strong> Mes ' . (int) $mes . ', Semana ' . (int) $semana_del_mes . ', Año ' . (int) $anio . '</p>';
        $cuerpo_correo .= '<p><strong>Resumen de registros:</strong></p><ul>';

        for ( $i = 0; $i < $rows; $i++ ) {
            $dep_id = absint( $dependencias[ $i ] ?? 0 );
            if ( ! $dep_id ) {
                continue;
            }
            $cuerpo_correo .= '<li><strong>' . esc_html( get_the_title( $dep_id ) ) . ':</strong> ';
            $cuerpo_correo .= 'Pólizas: ' . max( 0, absint( $polizas[ $i ] ?? 0 ) ) . ', ';
            $cuerpo_correo .= 'Prima: $' . number_format( max( 0, (float) ( $primas_anualizadas[ $i ] ?? 0 ) ), 2 ) . ', ';
            $cuerpo_correo .= 'Excedente: $' . number_format( max( 0, (float) ( $primas_excedentes[ $i ] ?? 0 ) ), 2 ) . '</li>';
        }

        $cuerpo_correo .= '</ul><p>Si algún dato es incorrecto, por favor contacta a un administrador.</p>';

        $cabeceras = [ 'Content-Type: text/html; charset=UTF-8' ];
        wp_mail( $user_email, $asunto, wp_kses_post( $cuerpo_correo ), $cabeceras );
    }

    wp_safe_redirect( $redirect_url );
    exit;
}
add_action( 'admin_post_invertis_crm_guardar_ventas_semanal', 'invertis_crm_handle_ventas_semanal_form_submission' );


/**
 * CÓDIGO PARA PROCESAR LA *ACTUALIZACIÓN* DE EMISIÓN
 */
function invertis_crm_handle_update_emision_submission() {
    global $wpdb;
    if ( ! isset($_POST['invertis_crm_edit_emision_nonce_field']) || ! wp_verify_nonce( $_POST['invertis_crm_edit_emision_nonce_field'], 'invertis_crm_edit_emision_nonce' ) ) {
        wp_die('Error de seguridad.');
    }
    if ( ! current_user_can('manage_options') ) {
        wp_die('No tienes permisos para esta acción.');
    }

    $item_id = intval($_POST['item_id']);
    $tabla_emision = $wpdb->prefix . 'emision_semanal';
    $entidad_id = intval($_POST['emision_entidad_id']);
    $dependencia_id = intval($_POST['dependencia_id']);
    $mes_input = sanitize_text_field($_POST['emision_mes']); // ej. 2025-11
    list($anio, $mes) = sscanf($mes_input, '%d-%d');
    $semana_del_mes = intval($_POST['emision_semana_del_mes']);
    $cantidad_polizas = intval($_POST['polizas']);
    $prima_anualizada = floatval($_POST['prima_anualizada']);
    $prima_excedente = floatval($_POST['prima_excedente']);

    if ( $item_id > 0 && $entidad_id > 0 && $dependencia_id > 0 && $anio > 0 && $mes > 0 && $semana_del_mes > 0 ) {
        $wpdb->update(
            $tabla_emision,
            [
                'entidad_id' => $entidad_id, 
                'dependencia_id' => $dependencia_id, 
                'anio' => $anio, 
                'mes' => $mes,                   
                'semana' => $semana_del_mes,    
                'cantidad_polizas' => $cantidad_polizas, 
                'prima_anualizada' => $prima_anualizada, 
                'prima_excedente' => $prima_excedente
            ],
            [ 'id' => $item_id ],
            [ '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%f' ],
            [ '%d' ]
        );
        $redirect_url = admin_url('admin.php?page=invertis-crm-consulta-emision&message=updated');
        wp_redirect($redirect_url);
        exit;
    }

    $redirect_url = admin_url('admin.php?page=invertis-crm-edit-emision&item_id=' . $item_id . '&message=error');
    wp_redirect($redirect_url);
    exit;
}
add_action( 'admin_post_invertis_crm_actualizar_emision', 'invertis_crm_handle_update_emision_submission' );


/**
 * CÓDIGO PARA PROCESAR LA *ACTUALIZACIÓN* DE VENTA
 */
function invertis_crm_handle_update_venta_submission() {
    global $wpdb;
    if ( ! isset($_POST['invertis_crm_edit_venta_nonce_field']) || ! wp_verify_nonce( $_POST['invertis_crm_edit_venta_nonce_field'], 'invertis_crm_edit_venta_nonce' ) ) {
        wp_die('Error de seguridad.');
    }
    if ( ! current_user_can('manage_options') ) {
        wp_die('No tienes permisos para esta acción.');
    }

    $item_id = intval($_POST['item_id']);
    $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
    $entidad_id = intval($_POST['ventas_entidad_id']);
    $dependencia_id = intval($_POST['dependencia_id']);
    $mes_input = sanitize_text_field($_POST['ventas_mes']);
    list($anio, $mes) = sscanf($mes_input, '%d-%d');
    $total_solicitudes = intval($_POST['solicitudes']);
    $prima_anualizada = floatval($_POST['prima_anualizada']);
    $prima_excedente = floatval($_POST['prima_excedente']);
    $prima_adicional = floatval($_POST['prima_adicional']);
    $solicitudes_adicionales = intval($_POST['solicitudes_adicionales']);

    if ( $item_id > 0 && $entidad_id > 0 && $dependencia_id > 0 && $anio > 0 && $mes > 0 ) {
        $wpdb->update(
            $tabla_ventas,
            [
                'entidad_id' => $entidad_id, 
                'dependencia_id' => $dependencia_id, 
                'anio' => $anio, 
                'mes' => $mes, 
                'total_solicitudes' => $total_solicitudes, 
                'prima_anualizada' => $prima_anualizada, 
                'prima_excedente' => $prima_excedente,
                'prima_adicional' => $prima_adicional,
                'solicitudes_adicionales' => $solicitudes_adicionales
            ],
            [ 'id' => $item_id ],
            [ '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%f', '%d' ],
            [ '%d' ]
        );
        $redirect_url = admin_url('admin.php?page=invertis-crm-consulta-ventas&message=updated');
        wp_redirect($redirect_url);
        exit;
    }

    $redirect_url = admin_url('admin.php?page=invertis-crm-edit-venta&item_id=' . $item_id . '&message=error');
    wp_redirect($redirect_url);
    exit;
}
add_action( 'admin_post_invertis_crm_actualizar_venta', 'invertis_crm_handle_update_venta_submission' );

/**
 * CÓDIGO PARA PROCESAR LA *ACTUALIZACIÓN* DE VENTA SEMANAL
 */
function invertis_crm_handle_update_venta_semanal_submission() {
    global $wpdb;
    if ( ! isset($_POST['invertis_crm_edit_venta_semanal_nonce_field']) || ! wp_verify_nonce( $_POST['invertis_crm_edit_venta_semanal_nonce_field'], 'invertis_crm_edit_venta_semanal_nonce' ) ) {
        wp_die('Error de seguridad.');
    }
    if ( ! current_user_can('manage_options') ) {
        wp_die('No tienes permisos para esta acción.');
    }

    $item_id = intval($_POST['item_id']);
    $tabla_ventas_semanal = $wpdb->prefix . 'ventas_semanal';
    $entidad_id = intval($_POST['ventas_entidad_id']);
    $dependencia_id = intval($_POST['dependencia_id']);
    
    $mes_input = sanitize_text_field($_POST['ventas_mes']);
    list($anio, $mes) = sscanf($mes_input, '%d-%d');
    $semana_del_mes = intval($_POST['ventas_semana_del_mes']);
    
    $cantidad_polizas = intval($_POST['polizas']);
    $prima_anualizada = floatval($_POST['prima_anualizada']);
    $prima_excedente = floatval($_POST['prima_excedente']);

    if ( $item_id > 0 && $entidad_id > 0 && $dependencia_id > 0 && $anio > 0 && $mes > 0 && $semana_del_mes > 0 ) {
        $wpdb->update(
            $tabla_ventas_semanal,
            [
                'entidad_id' => $entidad_id, 
                'dependencia_id' => $dependencia_id, 
                'anio' => $anio, 
                'mes' => $mes,
                'semana' => $semana_del_mes,
                'cantidad_polizas' => $cantidad_polizas, 
                'prima_anualizada' => $prima_anualizada, 
                'prima_excedente' => $prima_excedente
            ],
            [ 'id' => $item_id ],
            [ '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%f' ],
            [ '%d' ]
        );
        $redirect_url = admin_url('admin.php?page=invertis-crm-consulta-ventas-semanal&message=updated');
        wp_redirect($redirect_url);
        exit;
    }

    $redirect_url = admin_url('admin.php?page=invertis-crm-edit-venta-semanal&item_id=' . $item_id . '&message=error');
    wp_redirect($redirect_url);
    exit;
}
add_action( 'admin_post_invertis_crm_actualizar_venta_semanal', 'invertis_crm_handle_update_venta_semanal_submission' );


// --- PÁGINAS DE CONSULTA Y EDICIÓN (SOLO PARA ADMIN EN WP-ADMIN) ---

/**
 * CÓDIGO DE CONSULTA DE EMISIONES (WP-ADMIN)
 */
function invertis_crm_render_consulta_emision_page( $is_ajax = false ) {
    global $wpdb;
    
    $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1]);
    $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1]);
    $entidades_options = ['Agentes' => $agentes, 'Supervisiones' => $supervisiones];

    $filtro_anio = isset($_REQUEST['filtro_anio']) ? intval($_REQUEST['filtro_anio']) : date('Y');
    $filtro_mes = isset($_REQUEST['filtro_mes']) ? intval($_REQUEST['filtro_mes']) : '';
    $filtro_semana = isset($_REQUEST['filtro_semana']) ? intval($_REQUEST['filtro_semana']) : '';
    $filtro_entidad = isset($_REQUEST['filtro_entidad']) ? intval($_REQUEST['filtro_entidad']) : '';

    $tabla_emision = $wpdb->prefix . 'emision_semanal';
    $tabla_posts = $wpdb->prefix . 'posts';
    $tabla_users = $wpdb->prefix . 'users';

    $sql = "SELECT e.*, 
                   entidad.post_title AS entidad_nombre, 
                   dep.post_title AS dependencia_nombre, 
                   u.display_name AS usuario_nombre
            FROM {$tabla_emision} e
            LEFT JOIN {$tabla_posts} entidad ON e.entidad_id = entidad.ID
            LEFT JOIN {$tabla_posts} dep ON e.dependencia_id = dep.ID
            LEFT JOIN {$tabla_users} u ON e.registrado_por_usuario_id = u.ID
            WHERE 1=1";
    
    $params = [];
    if ( $filtro_anio ) { $sql .= " AND e.anio = %d"; $params[] = $filtro_anio; }
    if ( $filtro_mes ) { $sql .= " AND e.mes = %d"; $params[] = $filtro_mes; }
    if ( $filtro_semana ) { $sql .= " AND e.semana = %d"; $params[] = $filtro_semana; }
    if ( $filtro_entidad ) { $sql .= " AND e.entidad_id = %d"; $params[] = $filtro_entidad; }

    $sql .= " ORDER BY e.anio DESC, e.mes DESC, e.semana DESC, e.id DESC";
    $query = invertis_crm_prepare_sql( $sql, $params );
    $resultados = $wpdb->get_results( $query );
if ( ! $is_ajax ) : ?>
        <div class="wrap">
            <h1><span class="dashicons-before dashicons-search"></span> Consultar Emisiones</h1>
            <p>Busca, edita o elimina registros de emisión.</p>
    <?php endif; ?>

    <div class="crm-fade-in">
        <?php if ( $is_ajax ) : ?>
            <h1 class="crm-page-title">Consultar Emisiones</h1>
            <p class="crm-page-subtitle">Busca, edita o elimina registros de emisión.</p>
        <?php endif; ?>

        <?php 
        if ( isset($_GET['message']) && $_GET['message'] == 'deleted' ) { echo '<div id="message" class="updated notice is-dismissible"><p>Registro eliminado exitosamente.</p></div>'; }
        if ( isset($_GET['message']) && $_GET['message'] == 'updated' ) { echo '<div id="message" class="updated notice is-dismissible"><p>Registro actualizado exitosamente.</p></div>'; }
        ?>

        <form method="POST" action="<?php echo esc_url( $is_ajax ? home_url('/app#consultar-emisiones') : admin_url('admin.php?page=invertis-crm-consulta-emision') ); ?>" class="crm-filters">
            <input type="hidden" name="page" value="invertis-crm-consulta-emision">
            
            <div class="crm-filter-group">
                <label for="filtro-anio">Año:</label>
                <input type="number" id="filtro-anio" name="filtro_anio" value="<?php echo esc_attr($filtro_anio); ?>" placeholder="Año (ej. 2025)">
            </div>
            
            <div class="crm-filter-group">
                <label for="filtro-mes">Mes:</label>
                <input type="number" id="filtro-mes" name="filtro_mes" value="<?php echo esc_attr($filtro_mes); ?>" placeholder="Mes (ej. 11)">
            </div>
            
            <div class="crm-filter-group">
                <label for="filtro-semana">Semana:</label>
                <input type="number" id="filtro-semana" name="filtro_semana" value="<?php echo esc_attr($filtro_semana); ?>" placeholder="Semana (ej. 2)">
            </div>
            
            <div class="crm-filter-group">
                <label for="filtro-entidad">Entidad:</label>
                <select id="filtro-entidad" name="filtro_entidad">
                    <option value="">Todas las entidades</option>
                    <?php foreach ( $entidades_options as $label => $posts ) : ?>
                        <optgroup label="<?php echo esc_attr($label); ?>">
                            <?php foreach ( $posts as $post ) : ?>
                                <option value="<?php echo esc_attr($post->ID); ?>" <?php selected($filtro_entidad, $post->ID); ?>>
                                    <?php echo esc_html($post->post_title); ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="crm-filters-buttons">
                <?php submit_button('Filtrar', 'primary', 'submit_filtros', false); ?>
                <a href="<?php echo esc_url( $is_ajax ? home_url('/app#consultar-emisiones') : admin_url('admin.php?page=invertis-crm-consulta-emision') ); ?>" class="button">Limpiar</a>
            </div>
        </form>

        <table class="crm-consulta-tabla widefat fixed" cellspacing="0">
            <thead> <tr>
                <th scope="col" class="manage-column">Mes/Sem/Año</th> <th scope="col" class="manage-column">Entidad</th>
                <th scope="col" class="manage-column">Dependencia</th> <th scope="col" class="manage-column">Pólizas</th>
                <th scope="col" class="manage-column">Prima Seguro</th> <th scope="col" class="manage-column">Prima Excedente</th>
                <th scope="col" class="manage-column">Registrado por</th>
            </tr> </thead>
            <tbody>
                <?php if ( ! empty($resultados) ) : foreach ( $resultados as $item ) : ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($item->mes . '/' . $item->semana . '/' . $item->anio); ?></strong>
                            <div class="row-actions">
                                <?php $edit_link = admin_url('admin.php?page=invertis-crm-edit-emision&item_id=' . $item->id); ?>
                                <span><a href="<?php echo esc_url($edit_link); ?>" <?php if($is_ajax) echo 'target="_blank"'; ?>>Editar</a></span> | 
                                <span class="delete">
                                    <?php $delete_link = wp_nonce_url( admin_url('admin.php?page=invertis-crm-consulta-emision&action=delete-emision&item_id=' . $item->id), 'delete_emision_nonce_' . $item->id ); ?>
                                    <a href="<?php echo esc_url($delete_link); ?>" onclick="return confirm('¿Estás seguro de que deseas eliminar este registro? Esta acción no se puede deshacer.')">Eliminar</a>
                                </span>
                            </div>
                        </td>
                        <td><?php echo esc_html($item->entidad_nombre); ?></td> <td><?php echo esc_html($item->dependencia_nombre); ?></td>
                        <td><?php echo esc_html($item->cantidad_polizas); ?></td> <td>$<?php echo esc_html(number_format($item->prima_anualizada, 2)); ?></td>
                        <td>$<?php echo esc_html(number_format($item->prima_excedente, 2)); ?></td> <td><?php echo esc_html($item->usuario_nombre); ?></td>
                    </tr>
                <?php endforeach; else : ?>
                    <tr><td colspan="7" style="text-align: center; padding: 20px;">No se encontraron registros con los filtros seleccionados.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
    if ( ! $is_ajax ) : ?>
        </div>
    <?php endif;
}

/**
 * CÓDIGO DE CONSULTA DE VENTAS (WP-ADMIN)
 */
function invertis_crm_render_consulta_ventas_page( $is_ajax = false ) {
    global $wpdb;
    
    $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1]);
    $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1]);
    $entidades_options = ['Agentes' => $agentes, 'Supervisiones' => $supervisiones];
    $meses_es = ["", "Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];

    $filtro_mes_anio = isset($_REQUEST['filtro_mes_anio']) ? sanitize_text_field($_REQUEST['filtro_mes_anio']) : date('Y-m');
    $filtro_entidad = isset($_REQUEST['filtro_entidad']) ? intval($_REQUEST['filtro_entidad']) : '';
    list($filtro_anio, $filtro_mes) = sscanf($filtro_mes_anio, '%d-%d');

    $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
    $tabla_posts = $wpdb->prefix . 'posts';
    $tabla_users = $wpdb->prefix . 'users';

    $sql = "SELECT v.*, 
                   entidad.post_title AS entidad_nombre, 
                   dep.post_title AS dependencia_nombre, 
                   u.display_name AS usuario_nombre
            FROM {$tabla_ventas} v
            LEFT JOIN {$tabla_posts} entidad ON v.entidad_id = entidad.ID
            LEFT JOIN {$tabla_posts} dep ON v.dependencia_id = dep.ID
            LEFT JOIN {$tabla_users} u ON v.registrado_por_usuario_id = u.ID
            WHERE 1=1";
    
    $params = [];
    if ( $filtro_anio ) { $sql .= " AND v.anio = %d"; $params[] = $filtro_anio; }
    if ( $filtro_mes ) { $sql .= " AND v.mes = %d"; $params[] = $filtro_mes; }
    if ( $filtro_entidad ) { $sql .= " AND v.entidad_id = %d"; $params[] = $filtro_entidad; }

    $sql .= " ORDER BY v.anio DESC, v.mes DESC, v.id DESC";
    $query = invertis_crm_prepare_sql( $sql, $params );
    $resultados = $wpdb->get_results( $query );
if ( ! $is_ajax ) : ?>
    <div class="wrap">
        <h1><span class="dashicons-before dashicons-search"></span> Consultar Ventas</h1>
        <p>Busca, edita o elimina registros de ventas mensuales.</p>
    <?php endif; ?>

    <div class="crm-fade-in">
        <?php if ( $is_ajax ) : ?>
            <h1 class="crm-page-title">Consultar Ventas</h1>
            <p class="crm-page-subtitle">Busca, edita o elimina registros de ventas mensuales.</p>
        <?php endif; ?>

        <?php 
        if ( isset($_GET['message']) && $_GET['message'] == 'deleted' ) { echo '<div id="message" class="updated notice is-dismissible"><p>Registro eliminado exitosamente.</p></div>'; }
        if ( isset($_GET['message']) && $_GET['message'] == 'updated' ) { echo '<div id="message" class="updated notice is-dismissible"><p>Registro actualizado exitosamente.</p></div>'; }
        ?>

        <form method="POST" action="<?php echo esc_url( $is_ajax ? home_url('/app#consultar-ventas') : admin_url('admin.php?page=invertis-crm-consulta-ventas') ); ?>" class="crm-filters">
            <input type="hidden" name="page" value="invertis-crm-consulta-ventas">
            
            <div class="crm-filter-group">
                <label for="filtro-mes-anio">Mes/Año:</label>
                <input type="month" id="filtro-mes-anio" name="filtro_mes_anio" value="<?php echo esc_attr($filtro_mes_anio); ?>">
            </div>
            
            <div class="crm-filter-group">
                <label for="filtro-entidad">Entidad:</label>
                <select id="filtro-entidad" name="filtro_entidad">
                    <option value="">Todas las entidades</option>
                    <?php foreach ( $entidades_options as $label => $posts ) : ?>
                        <optgroup label="<?php echo esc_attr($label); ?>">
                            <?php foreach ( $posts as $post ) : ?>
                                <option value="<?php echo esc_attr($post->ID); ?>" <?php selected($filtro_entidad, $post->ID); ?>>
                                    <?php echo esc_html($post->post_title); ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="crm-filters-buttons">
                <?php submit_button('Filtrar', 'primary', 'submit_filtros', false); ?>
                <a href="<?php echo esc_url( $is_ajax ? home_url('/app#consultar-ventas') : admin_url('admin.php?page=invertis-crm-consulta-ventas') ); ?>" class="button">Limpiar</a>
            </div>
        </form>

        <table class="crm-consulta-tabla widefat fixed" cellspacing="0">
            <thead> <tr>
                <th scope="col" class="manage-column">Mes/Año</th> <th scope="col" classs="manage-column">Entidad</th>
                <th scope="col" class="manage-column">Dependencia</th> <th scope="col" class="manage-column">Solicitudes</th>
                <th scope="col" class="manage-column">Sol. Adic</th>
                <th scope="col" class="manage-column">Prima Seguro</th> <th scope="col" class="manage-column">Prima Excedente</th>
                <th scope="col" class="manage-column">Prima Adicional</th>
                <th scope="col" class="manage-column">Registrado por</th>
            </tr> </thead>
            <tbody>
                <?php if ( ! empty($resultados) ) : foreach ( $resultados as $item ) : ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($meses_es[$item->mes] . ' / ' . $item->anio); ?></strong>
                            <div class="row-actions">
                                <?php $edit_link = admin_url('admin.php?page=invertis-crm-edit-venta&item_id=' . $item->id); ?>
                                <span><a href="<?php echo esc_url($edit_link); ?>" <?php if($is_ajax) echo 'target="_blank"'; ?>>Editar</a></span> | 
                                <span class="delete">
                                    <?php $delete_link = wp_nonce_url( admin_url('admin.php?page=invertis-crm-consulta-ventas&action=delete-venta&item_id=' . $item->id), 'delete_venta_nonce_' . $item->id ); ?>
                                    <a href="<?php echo esc_url($delete_link); ?>" onclick="return confirm('¿Estás seguro de que deseas eliminar este registro? Esta acción no se puede deshacer.')">Eliminar</a>
                                </span>
                            </div>
                        </td>
                        <td><?php echo esc_html($item->entidad_nombre); ?></td> <td><?php echo esc_html($item->dependencia_nombre); ?></td>
                        <td><?php echo esc_html($item->total_solicitudes); ?></td> 
                        <td><?php echo esc_html(isset($item->solicitudes_adicionales) ? $item->solicitudes_adicionales : 0); ?></td>
                        <td>$<?php echo esc_html(number_format($item->prima_anualizada, 2)); ?></td>
                        <td>$<?php echo esc_html(number_format($item->prima_excedente, 2)); ?></td> 
                        <td>$<?php echo esc_html(number_format(isset($item->prima_adicional) ? $item->prima_adicional : 0, 2)); ?></td>
                        <td><?php echo esc_html($item->usuario_nombre); ?></td>
                    </tr>
                <?php endforeach; else : ?>
                    <tr><td colspan="9" style="text-align: center; padding: 20px;">No se encontraron registros con los filtros seleccionados.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
    if ( ! $is_ajax ) : ?>
        </div>
    <?php endif;
}


/**
 * CÓDIGO DE CONSULTA DE VENTAS SEMANAL (WP-ADMIN)
 */
function invertis_crm_render_consulta_ventas_semanal_page() {
    global $wpdb;
    
    $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1]);
    $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1]);
    $entidades_options = ['Agentes' => $agentes, 'Supervisiones' => $supervisiones];

    $filtro_anio = isset($_REQUEST['filtro_anio']) ? intval($_REQUEST['filtro_anio']) : date('Y');
    $filtro_mes = isset($_REQUEST['filtro_mes']) ? intval($_REQUEST['filtro_mes']) : '';
    $filtro_semana = isset($_REQUEST['filtro_semana']) ? intval($_REQUEST['filtro_semana']) : '';
    $filtro_entidad = isset($_REQUEST['filtro_entidad']) ? intval($_REQUEST['filtro_entidad']) : '';

    $tabla_ventas_semanal = $wpdb->prefix . 'ventas_semanal';
    $tabla_posts = $wpdb->prefix . 'posts';
    $tabla_users = $wpdb->prefix . 'users';

    $sql = "SELECT e.*, 
                   entidad.post_title AS entidad_nombre, 
                   dep.post_title AS dependencia_nombre, 
                   u.display_name AS usuario_nombre
            FROM {$tabla_ventas_semanal} e
            LEFT JOIN {$tabla_posts} entidad ON e.entidad_id = entidad.ID
            LEFT JOIN {$tabla_posts} dep ON e.dependencia_id = dep.ID
            LEFT JOIN {$tabla_users} u ON e.registrado_por_usuario_id = u.ID
            WHERE 1=1";
    
    $params = [];
    if ( $filtro_anio ) { $sql .= " AND e.anio = %d"; $params[] = $filtro_anio; }
    if ( $filtro_mes ) { $sql .= " AND e.mes = %d"; $params[] = $filtro_mes; }
    if ( $filtro_semana ) { $sql .= " AND e.semana = %d"; $params[] = $filtro_semana; }
    if ( $filtro_entidad ) { $sql .= " AND e.entidad_id = %d"; $params[] = $filtro_entidad; }

    $sql .= " ORDER BY e.anio DESC, e.mes DESC, e.semana DESC, e.id DESC";
    $query = invertis_crm_prepare_sql( $sql, $params );
    $resultados = $wpdb->get_results( $query );
?>
    <div class="wrap">
        <h1><span class="dashicons-before dashicons-search"></span> Consultar Ventas Semanal</h1>
        <p>Busca, edita o elimina registros de ventas semanal.</p>

        <?php 
        if ( isset($_GET['message']) && $_GET['message'] == 'deleted' ) { echo '<div id="message" class="updated notice is-dismissible"><p>Registro eliminado exitosamente.</p></div>'; }
        if ( isset($_GET['message']) && $_GET['message'] == 'updated' ) { echo '<div id="message" class="updated notice is-dismissible"><p>Registro actualizado exitosamente.</p></div>'; }
        ?>

        <form method="POST" action="<?php echo esc_url( admin_url('admin.php?page=invertis-crm-consulta-ventas-semanal') ); ?>" class="crm-filters">
            <input type="hidden" name="page" value="invertis-crm-consulta-ventas-semanal">
            
            <div class="crm-filter-group">
                <label for="filtro-anio">Año:</label>
                <input type="number" id="filtro-anio" name="filtro_anio" value="<?php echo esc_attr($filtro_anio); ?>" placeholder="Año (ej. 2025)">
            </div>
            
            <div class="crm-filter-group">
                <label for="filtro-mes">Mes:</label>
                <input type="number" id="filtro-mes" name="filtro_mes" value="<?php echo esc_attr($filtro_mes); ?>" placeholder="Mes (ej. 11)">
            </div>
            
            <div class="crm-filter-group">
                <label for="filtro-semana">Semana:</label>
                <input type="number" id="filtro-semana" name="filtro_semana" value="<?php echo esc_attr($filtro_semana); ?>" placeholder="Semana (ej. 2)">
            </div>
            
            <div class="crm-filter-group">
                <label for="filtro-entidad">Entidad:</label>
                <select id="filtro-entidad" name="filtro_entidad">
                    <option value="">Todas las entidades</option>
                    <?php foreach ( $entidades_options as $label => $posts ) : ?>
                        <optgroup label="<?php echo esc_attr($label); ?>">
                            <?php foreach ( $posts as $post ) : ?>
                                <option value="<?php echo esc_attr($post->ID); ?>" <?php selected($filtro_entidad, $post->ID); ?>>
                                    <?php echo esc_html($post->post_title); ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="crm-filters-buttons">
                <?php submit_button('Filtrar', 'primary', 'submit_filtros', false); ?>
                <a href="<?php echo esc_url( admin_url('admin.php?page=invertis-crm-consulta-ventas-semanal') ); ?>" class="button">Limpiar</a>
            </div>
        </form>

        <table class="crm-consulta-tabla widefat fixed" cellspacing="0">
            <thead> <tr>
                <th scope="col" class="manage-column">Mes/Sem/Año</th> <th scope="col" class="manage-column">Entidad</th>
                <th scope="col" class="manage-column">Dependencia</th> <th scope="col" class="manage-column">Pólizas</th>
                <th scope="col" class="manage-column">Prima Seguro</th> <th scope="col" class="manage-column">Prima Excedente</th>
                <th scope="col" class="manage-column">Registrado por</th>
            </tr> </thead>
            <tbody>
                <?php if ( ! empty($resultados) ) : foreach ( $resultados as $item ) : ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($item->mes . '/' . $item->semana . '/' . $item->anio); ?></strong>
                            <div class="row-actions">
                                <?php $edit_link = admin_url('admin.php?page=invertis-crm-edit-venta-semanal&item_id=' . $item->id); ?>
                                <span><a href="<?php echo esc_url($edit_link); ?>">Editar</a></span> | 
                                <span class="delete">
                                    <?php $delete_link = wp_nonce_url( admin_url('admin.php?page=invertis-crm-consulta-ventas-semanal&action=delete-venta-semanal&item_id=' . $item->id), 'delete_venta_semanal_nonce_' . $item->id ); ?>
                                    <a href="<?php echo esc_url($delete_link); ?>" onclick="return confirm('¿Estás seguro de que deseas eliminar este registro? Esta acción no se puede deshacer.')">Eliminar</a>
                                </span>
                            </div>
                        </td>
                        <td><?php echo esc_html($item->entidad_nombre); ?></td> <td><?php echo esc_html($item->dependencia_nombre); ?></td>
                        <td><?php echo esc_html($item->cantidad_polizas); ?></td> <td>$<?php echo esc_html(number_format($item->prima_anualizada, 2)); ?></td>
                        <td>$<?php echo esc_html(number_format($item->prima_excedente, 2)); ?></td> <td><?php echo esc_html($item->usuario_nombre); ?></td>
                    </tr>
                <?php endforeach; else : ?>
                    <tr><td colspan="7" style="text-align: center; padding: 20px;">No se encontraron registros con los filtros seleccionados.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}


/**
 * CÓDIGO PARA PÁGINA DE EDICIÓN DE EMISIÓN (WP-ADMIN)
 */
function invertis_crm_render_edit_emision_page() {
    global $wpdb;
    $item_id = isset($_GET['item_id']) ? intval($_GET['item_id']) : 0;
    if ( $item_id === 0 ) { echo '<div class="wrap"><h1>Error</h1><p>No se especificó un registro para editar.</p></div>'; return; }

    $tabla_emision = $wpdb->prefix . 'emision_semanal';
    $item = $wpdb->get_row( $wpdb->prepare("SELECT * FROM $tabla_emision WHERE id = %d", $item_id) );
    if ( ! $item ) { echo '<div class="wrap"><h1>Error</h1><p>El registro no fue encontrado.</p></div>'; return; }

    $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1]);
    $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1]);
    $entidades_options = ['Agentes' => $agentes, 'Supervisiones' => $supervisiones];
    $dependencias = get_posts(['post_type' => 'dependencia', 'posts_per_page' => -1]);

    $mes_valor = $item->anio . '-' . str_pad($item->mes, 2, '0', STR_PAD_LEFT);
    $semana_valor = $item->semana;
    ?>
    <div class="wrap">
        <h1><span class="dashicons-before dashicons-edit"></span> Editar Registro de Emisión</h1>
        <p>Modifica los datos del registro y guarda los cambios.</p>

        <?php if ( isset($_GET['message']) && $_GET['message'] == 'error' ) { echo '<div id="message" class="error notice is-dismissible"><p>Hubo un error al actualizar. Verifica los datos.</p></div>'; } ?>

        <form method="POST" action="<?php echo admin_url( 'admin-post.php' ); ?>" class="form-container">
            <input type="hidden" name="action" value="invertis_crm_actualizar_emision">
            <input type="hidden" name="item_id" value="<?php echo esc_attr($item->id); ?>">
            <?php wp_nonce_field( 'invertis_crm_edit_emision_nonce', 'invertis_crm_edit_emision_nonce_field' ); ?>

            <table class="form-table" role="presentation"> <tbody>
                <tr>
                    <th scope="row"><label for="emision-entidad">Agente / Supervisión</label></th>
                    <td> <select id="emision-entidad" name="emision_entidad_id" required class="regular-text">
                        <option value="">-- Seleccione una entidad --</option>
                        <?php foreach ( $entidades_options as $label => $posts ) : ?>
                            <optgroup label="<?php echo esc_attr($label); ?>">
                                <?php foreach ( $posts as $post ) : ?>
                                    <option value="<?php echo esc_attr($post->ID); ?>" <?php selected($item->entidad_id, $post->ID); ?>><?php echo esc_html($post->post_title); ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select> </td>
                </tr>
                <tr>
                    <th scope="row"><label for="emision-mes">Mes</label></th>
                    <td><input type="month" id="emision-mes" name="emision_mes" value="<?php echo esc_attr($mes_valor); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="emision-semana-del-mes">Semana del Mes</label></th>
                    <td>
                        <select id="emision-semana-del-mes" name="emision_semana_del_mes" required>
                            <option value="">-- Seleccione --</option>
                            <option value="1" <?php selected($semana_valor, 1); ?>>Semana 1</option>
                            <option value="2" <?php selected($semana_valor, 2); ?>>Semana 2</option>
                            <option value="3" <?php selected($semana_valor, 3); ?>>Semana 3</option>
                            <option value="4" <?php selected($semana_valor, 4); ?>>Semana 4</option>
                            <option value="5" <?php selected($semana_valor, 5); ?>>Semana 5</option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="dependencia-id">Dependencia</label></th>
                    <td> <select id="dependencia-id" name="dependencia_id" required class="regular-text">
                        <option value="">-- Seleccione --</option>
                        <?php foreach ($dependencias as $dep) : ?>
                            <option value="<?php echo esc_attr($dep->ID); ?>" <?php selected($item->dependencia_id, $dep->ID); ?>><?php echo esc_html($dep->post_title); ?></option>
                        <?php endforeach; ?>
                    </select> </td>
                </tr>
                <tr>
                    <th scope="row"><label for="polizas">Pólizas</label></th>
                    <td><input type="number" id="polizas" name="polizas" min="0" value="<?php echo esc_attr($item->cantidad_polizas); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="prima-anualizada">Prima de Seguro</label></th>
                    <td><input type="number" id="prima-anualizada" name="prima_anualizada" min="0" step="0.01" value="<?php echo esc_attr($item->prima_anualizada); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="prima-excedente">Prima Excedente</label></th>
                    <td><input type="number" id="prima-excedente" name="prima_excedente" min="0" step="0.01" value="<?php echo esc_attr($item->prima_excedente); ?>" required class="regular-text"></td>
                </tr>
            </tbody> </table>
            <hr>
            <?php submit_button( 'Actualizar Registro' ); ?>
        </form>
    </div>
    <?php
}

/**
 * CÓDIGO PARA PÁGINA DE EDICIÓN DE VENTA (WP-ADMIN)
 */
function invertis_crm_render_edit_venta_page() {
    global $wpdb;
    $item_id = isset($_GET['item_id']) ? intval($_GET['item_id']) : 0;
    if ( $item_id === 0 ) { echo '<div class="wrap"><h1>Error</h1><p>No se especificó un registro para editar.</p></div>'; return; }

    $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
    $item = $wpdb->get_row( $wpdb->prepare("SELECT * FROM $tabla_ventas WHERE id = %d", $item_id) );
    if ( ! $item ) { echo '<div class="wrap"><h1>Error</h1><p>El registro no fue encontrado.</p></div>'; return; }

    $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1]);
    $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1]);
    $entidades_options = ['Agentes' => $agentes, 'Supervisiones' => $supervisiones];
    $dependencias = get_posts(['post_type' => 'dependencia', 'posts_per_page' => -1]);

    $mes_valor = $item->anio . '-' . str_pad($item->mes, 2, '0', STR_PAD_LEFT);
    ?>
    <div class="wrap">
        <h1><span class="dashicons-before dashicons-edit"></span> Editar Registro de Venta</h1>
        <p>Modifica los datos del registro y guarda los cambios.</p>

        <?php if ( isset($_GET['message']) && $_GET['message'] == 'error' ) { echo '<div id="message" class="error notice is-dismissible"><p>Hubo un error al actualizar. Verifica los datos.</p></div>'; } ?>

        <form method="POST" action="<?php echo admin_url( 'admin-post.php' ); ?>" class="form-container">
            <input type="hidden" name="action" value="invertis_crm_actualizar_venta">
            <input type="hidden" name="item_id" value="<?php echo esc_attr($item->id); ?>">
            <?php wp_nonce_field( 'invertis_crm_edit_venta_nonce', 'invertis_crm_edit_venta_nonce_field' ); ?>

            <table class="form-table" role="presentation"> <tbody>
                <tr>
                    <th scope="row"><label for="ventas-entidad">Agente / Supervisión</label></th>
                    <td> <select id="ventas-entidad" name="ventas_entidad_id" required class="regular-text">
                        <option value="">-- Seleccione una entidad --</option>
                        <?php foreach ( $entidades_options as $label => $posts ) : ?>
                            <optgroup label="<?php echo esc_attr($label); ?>">
                                <?php foreach ( $posts as $post ) : ?>
                                    <option value="<?php echo esc_attr($post->ID); ?>" <?php selected($item->entidad_id, $post->ID); ?>><?php echo esc_html($post->post_title); ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select> </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ventas-mes">Mes</label></th>
                    <td><input type="month" id="ventas-mes" name="ventas_mes" value="<?php echo esc_attr($mes_valor); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="dependencia-id">Dependencia</label></th>
                    <td> <select id="dependencia-id" name="dependencia_id" required class="regular-text">
                        <option value="">-- Seleccione --</option>
                        <?php foreach ($dependencias as $dep) : ?>
                            <option value="<?php echo esc_attr($dep->ID); ?>" <?php selected($item->dependencia_id, $dep->ID); ?>><?php echo esc_html($dep->post_title); ?></option>
                        <?php endforeach; ?>
                    </select> </td>
                </tr>
                <tr>
                    <th scope="row"><label for="solicitudes">Total Solicitudes</label></th>
                    <td><input type="number" id="solicitudes" name="solicitudes" min="0" value="<?php echo esc_attr($item->total_solicitudes); ?>" required class="regular-text"></td>
                </tr>
                <!-- Nuevo Campo: Solicitudes Adicionales -->
                <tr>
                    <th scope="row"><label for="solicitudes_adicionales">Solicitudes Adicionales</label></th>
                    <td><input type="number" id="solicitudes_adicionales" name="solicitudes_adicionales" min="0" value="<?php echo esc_attr(isset($item->solicitudes_adicionales) ? $item->solicitudes_adicionales : 0); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="prima-anualizada">Prima de Seguro</label></th>
                    <td><input type="number" id="prima-anualizada" name="prima_anualizada" min="0" step="0.01" value="<?php echo esc_attr($item->prima_anualizada); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="prima-excedente">Prima Excedente</label></th>
                    <td><input type="number" id="prima-excedente" name="prima_excedente" min="0" step="0.01" value="<?php echo esc_attr($item->prima_excedente); ?>" required class="regular-text"></td>
                </tr>
                <!-- Nuevo Campo: Prima Adicional -->
                <tr>
                    <th scope="row"><label for="prima-adicional">Prima Adicional</label></th>
                    <td><input type="number" id="prima-adicional" name="prima_adicional" min="0" step="0.01" value="<?php echo esc_attr(isset($item->prima_adicional) ? $item->prima_adicional : 0); ?>" required class="regular-text"></td>
                </tr>
            </tbody> </table>
            
            <hr>
            
            <?php submit_button( 'Actualizar Registro' ); ?>
        </form>
    </div>
    <?php
}

/**
 * CÓDIGO PARA PÁGINA DE EDICIÓN DE VENTA SEMANAL (WP-ADMIN)
 */
function invertis_crm_render_edit_venta_semanal_page() {
    global $wpdb;
    $item_id = isset($_GET['item_id']) ? intval($_GET['item_id']) : 0;
    if ( $item_id === 0 ) { echo '<div class="wrap"><h1>Error</h1><p>No se especificó un registro para editar.</p></div>'; return; }

    $tabla_ventas_semanal = $wpdb->prefix . 'ventas_semanal';
    $item = $wpdb->get_row( $wpdb->prepare("SELECT * FROM $tabla_ventas_semanal WHERE id = %d", $item_id) );
    if ( ! $item ) { echo '<div class="wrap"><h1>Error</h1><p>El registro no fue encontrado.</p></div>'; return; }

    $agentes = get_posts(['post_type' => 'agente', 'posts_per_page' => -1]);
    $supervisiones = get_posts(['post_type' => 'supervision', 'posts_per_page' => -1]);
    $entidades_options = ['Agentes' => $agentes, 'Supervisiones' => $supervisiones];
    $dependencias = get_posts(['post_type' => 'dependencia', 'posts_per_page' => -1]);

    $mes_valor = $item->anio . '-' . str_pad($item->mes, 2, '0', STR_PAD_LEFT);
    $semana_valor = $item->semana;
    ?>
    <div class="wrap">
        <h1><span class="dashicons-before dashicons-edit"></span> Editar Registro de Venta Semanal</h1>
        <p>Modifica los datos del registro y guarda los cambios.</p>

        <?php if ( isset($_GET['message']) && $_GET['message'] == 'error' ) { echo '<div id="message" class="error notice is-dismissible"><p>Hubo un error al actualizar. Verifica los datos.</p></div>'; } ?>

        <form method="POST" action="<?php echo admin_url( 'admin-post.php' ); ?>" class="form-container">
            <input type="hidden" name="action" value="invertis_crm_actualizar_venta_semanal">
            <input type="hidden" name="item_id" value="<?php echo esc_attr($item->id); ?>">
            <?php wp_nonce_field( 'invertis_crm_edit_venta_semanal_nonce', 'invertis_crm_edit_venta_semanal_nonce_field' ); ?>

            <table class="form-table" role="presentation"> <tbody>
                <tr>
                    <th scope="row"><label for="ventas-entidad">Agente / Supervisión</label></th>
                    <td> <select id="ventas-entidad" name="ventas_entidad_id" required class="regular-text">
                        <option value="">-- Seleccione una entidad --</option>
                        <?php foreach ( $entidades_options as $label => $posts ) : ?>
                            <optgroup label="<?php echo esc_attr($label); ?>">
                                <?php foreach ( $posts as $post ) : ?>
                                    <option value="<?php echo esc_attr($post->ID); ?>" <?php selected($item->entidad_id, $post->ID); ?>><?php echo esc_html($post->post_title); ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select> </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ventas-mes">Mes</label></th>
                    <td><input type="month" id="ventas-mes" name="ventas_mes" value="<?php echo esc_attr($mes_valor); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ventas-semana-del-mes">Semana del Mes</label></th>
                    <td>
                        <select id="ventas-semana-del-mes" name="ventas_semana_del_mes" required>
                            <option value="">-- Seleccione --</option>
                            <option value="1" <?php selected($semana_valor, 1); ?>>Semana 1</option>
                            <option value="2" <?php selected($semana_valor, 2); ?>>Semana 2</option>
                            <option value="3" <?php selected($semana_valor, 3); ?>>Semana 3</option>
                            <option value="4" <?php selected($semana_valor, 4); ?>>Semana 4</option>
                            <option value="5" <?php selected($semana_valor, 5); ?>>Semana 5</option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="dependencia-id">Dependencia</label></th>
                    <td> <select id="dependencia-id" name="dependencia_id" required class="regular-text">
                        <option value="">-- Seleccione --</option>
                        <?php foreach ($dependencias as $dep) : ?>
                            <option value="<?php echo esc_attr($dep->ID); ?>" <?php selected($item->dependencia_id, $dep->ID); ?>><?php echo esc_html($dep->post_title); ?></option>
                        <?php endforeach; ?>
                    </select> </td>
                </tr>
                <tr>
                    <th scope="row"><label for="polizas">Pólizas</label></th>
                    <td><input type="number" id="polizas" name="polizas" min="0" value="<?php echo esc_attr($item->cantidad_polizas); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="prima-anualizada">Prima de Seguro</label></th>
                    <td><input type="number" id="prima-anualizada" name="prima_anualizada" min="0" step="0.01" value="<?php echo esc_attr($item->prima_anualizada); ?>" required class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="prima-excedente">Prima Excedente</label></th>
                    <td><input type="number" id="prima-excedente" name="prima_excedente" min="0" step="0.01" value="<?php echo esc_attr($item->prima_excedente); ?>" required class="regular-text"></td>
                </tr>
            </tbody> </table>
            <hr>
            <?php submit_button( 'Actualizar Registro' ); ?>
        </form>
    </div>
    <?php
}

// --- PÁGINA DE REPORTES (WP-ADMIN) ---
function invertis_crm_render_reportes_page() {
    ?>
    <div class="wrap">
        <h1><span class="dashicons-before dashicons-download"></span> Generar Reportes</h1>
        <p>Selecciona el período y el tipo de reporte que deseas generar.</p>

        <!-- INICIO REPORTE VENTAS MENSUAL -->
        <div class="form-container" style="margin-bottom: 2rem;">
            <h2>Standing de Ventas Mensual</h2>
            <p>Genera un reporte de la suma de ventas mensuales por entidad, ordenado de mayor a menor.</p>
            <form method="POST" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank">
                <input type="hidden" name="action" value="invertis_crm_generar_reporte_ventas_mensual">
                <?php wp_nonce_field( 'invertis_crm_reporte_ventas_mensual_nonce', 'invertis_crm_reporte_ventas_mensual_nonce_field' ); ?>
                
                <table class="form-table">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="reporte_titulo">Título del Reporte</label></th>
                            <td><input type="text" id="reporte_titulo" name="reporte_titulo" class="regular-text" placeholder="Ej. Standing de Ventas Noviembre 2025"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="reporte_mes">Mes y Año</label></th>
                            <td><input type="month" id="reporte_mes" name="reporte_mes" value="<?php echo date('Y-m'); ?>" required></td>
                        </tr>
                        
                        <tr>
                            <th scope="row" colspan="2" style="padding-top: 20px;"><h3 style="margin:0; font-size: 1.1em; color: #1e3a8a;">Datos AESA (Opcional)</h3></th>
                        </tr>
                        <tr>
                            <th scope="row"><label for="aesa_mes_solicitudes">AESA Mensual - Solicitudes</label></th>
                            <td><input type="number" id="aesa_mes_solicitudes" name="aesa_mes_solicitudes" class="regular-text" min="0" placeholder="Cantidad de solicitudes"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="aesa_mes_prima">AESA Mensual - Prima Total</label></th>
                            <td><input type="number" id="aesa_mes_prima" name="aesa_mes_prima" class="regular-text" min="0" step="0.01" placeholder="Prima total mensual"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="aesa_acumulado_solicitudes">AESA Acumulado - Solicitudes</label></th>
                            <td><input type="number" id="aesa_acumulado_solicitudes" name="aesa_acumulado_solicitudes" class="regular-text" min="0" placeholder="Cantidad de solicitudes acumuladas"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="aesa_acumulado_prima">AESA Acumulado - Prima Total</label></th>
                            <td><input type="number" id="aesa_acumulado_prima" name="aesa_acumulado_prima" class="regular-text" min="0" step="0.01" placeholder="Prima total acumulada"></td>
                        </tr>
                    </tbody>
                </table>
                <?php submit_button( 'Generar Reporte Mensual' ); ?>
            </form>
        </div>
        <!-- FIN REPORTE VENTAS MENSUAL -->
        
        <!-- INICIO REPORTE VENTAS SEMANAL -->
        <div class="form-container">
            <h2>Reporte de Ventas Semanal (Formato Excel)</h2>
            <p>Genera un reporte pivotante de ventas semanales (agentes/supervisiones vs dependencias).</p>
            <form method="POST" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank">
                <input type="hidden" name="action" value="invertis_crm_generar_reporte_ventas_semanal">
                <?php wp_nonce_field( 'invertis_crm_reporte_ventas_semanal_nonce', 'invertis_crm_reporte_ventas_semanal_nonce_field' ); ?>
                
                <table class="form-table">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="reporte_titulo_semanal">Título Personalizado</label></th>
                            <td><input type="text" id="reporte_titulo_semanal" name="reporte_titulo_semanal" class="regular-text" placeholder="Ej. REPORTE DE PRIMA SEMANAL 03 AL 07 NOV 2025"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="reporte_semanal_anio">Año</label></th>
                            <td><input type="number" id="reporte_semanal_anio" name="reporte_semanal_anio" value="<?php echo date('Y'); ?>" placeholder="Año (ej. 2025)"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="reporte_semanal_mes">Mes</label></th>
                            <td><input type="number" id="reporte_semanal_mes" name="reporte_semanal_mes" placeholder="Mes (ej. 11)"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="reporte_semanal_semana">Semana</label></th>
                            <td><input type="number" id="reporte_semanal_semana" name="reporte_semanal_semana" placeholder="Semana (1-5, dejar vacío para todo el mes)"></td>
                        </tr>
                    </tbody>
                </table>
                <?php submit_button( 'Generar Reporte Semanal' ); ?>
            </form>
        </div>
        <!-- FIN REPORTE VENTAS SEMANAL -->

    </div>
    <?php
}

/**
 * CÓDIGO PARA *GENERAR* EL REPORTE DE VENTAS MENSUAL
 */
function invertis_crm_handle_reporte_ventas_mensual() {
    if ( ! isset($_POST['invertis_crm_reporte_ventas_mensual_nonce_field']) || ! wp_verify_nonce( $_POST['invertis_crm_reporte_ventas_mensual_nonce_field'], 'invertis_crm_reporte_ventas_mensual_nonce' ) ) {
        wp_die('Error de seguridad.');
    }
    if ( ! current_user_can('manage_options') ) {
        wp_die('No tienes permisos para esta acción.');
    }

    global $wpdb;
    $mes_input = sanitize_text_field($_POST['reporte_mes']);
    list($anio, $mes) = sscanf($mes_input, '%d-%d');
    $meses_es = ["", "Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];

    $titulo_personalizado = sanitize_text_field($_POST['reporte_titulo']);
    $titulo_reporte = $titulo_personalizado ? $titulo_personalizado : 'Standing de Ventas mensual (' . $meses_es[$mes] . ' ' . $anio . ')';
    
    $aesa_mes_solicitudes = intval($_POST['aesa_mes_solicitudes']);
    $aesa_mes_prima = floatval($_POST['aesa_mes_prima']);
    $aesa_acumulado_solicitudes = intval($_POST['aesa_acumulado_solicitudes']);
    $aesa_acumulado_prima = floatval($_POST['aesa_acumulado_prima']);

    // --- CONSULTA 1: DATOS DEL MES (PARA EL RANKING MENSUAL) ---
    // NOTA: No incluye prima_adicional (según requerimiento)
    $tabla_ventas = $wpdb->prefix . 'ventas_mensuales';
    $tabla_posts = $wpdb->prefix . 'posts';
    $sql_mes = "SELECT 
                    ent.post_title AS entidad_nombre,
                    SUM(v.total_solicitudes) AS total_solicitudes,
                    SUM(v.prima_anualizada) AS total_prima
                 FROM {$tabla_ventas} v
                 LEFT JOIN {$tabla_posts} ent ON v.entidad_id = ent.ID
                 WHERE v.anio = %d AND v.mes = %d
                 GROUP BY v.entidad_id
                 ORDER BY total_prima DESC";
    
    $resultados_mes = $wpdb->get_results( $wpdb->prepare($sql_mes, $anio, $mes) );

    // --- CONSULTA 2: DATOS ACUMULADOS (PARA EL RANKING ANUAL) ---
    $sql_anual = "SELECT 
                    ent.post_title AS entidad_nombre,
                    SUM(v.total_solicitudes) AS total_solicitudes,
                    SUM(v.prima_anualizada) AS total_prima
                 FROM {$tabla_ventas} v
                 LEFT JOIN {$tabla_posts} ent ON v.entidad_id = ent.ID
                 WHERE v.anio = %d AND v.mes <= %d
                 GROUP BY v.entidad_id
                 ORDER BY total_prima DESC";
    
    $resultados_anual = $wpdb->get_results( $wpdb->prepare($sql_anual, $anio, $mes) );

    $ganador_nombre = "N/A";
    if ( ! empty($resultados_mes) && $resultados_mes[0]->total_prima > 0 ) {
        $ganador_nombre = $resultados_mes[0]->entidad_nombre;
    }

    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title><?php echo esc_html($titulo_reporte); ?></title>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.5; font-size: 14px; }
            .report-container { max-width: 900px; margin: 20px auto; }
            h1 { text-align: center; color: #1e3a8a; }
            h2 { color: #1e3a8a; border-bottom: 2px solid #93c5fd; padding-bottom: 5px; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
            th, td { border: 1px solid #ddd; padding: 10px; text-align: left; }
            th { background-color: #dbeafe; color: #1e3a8a; }
            tbody tr:nth-child(odd) { background-color: #f4f4f4; }
            tfoot tr { background-color: #dbeafe; font-weight: bold; }
            tfoot tr:nth-child(2) { background-color: #ffeaa7; color: #78350f; font-weight: bold; } /* AESA Mensual */
            tfoot tr:nth-child(4) { background-color: #a7f3d0; color: #065f46; font-weight: bold; } /* AESA Acumulado */
            .total-prima { text-align: right; }
            .total-solicitudes { text-align: center; }
            .rank { width: 50px; text-align: center; }
            .report-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #93c5fd; padding-bottom: 10px; margin-bottom: 20px; }
            .report-header .logos { display: flex; gap: 15px; align-items: center; }
            .report-header img.logo-nr { height: 60px; }
            .report-header img.logo-gnp { height: 40px; }
            .report-header .titulo { text-align: right; }
            .report-footer { text-align: center; font-size: 0.8em; color: #999; margin-top: 30px; border-top: 1px solid #eee; padding-top: 10px; }
            .reconocimiento { border: 2px solid #1e3a8a; background: #f0f4ff; border-radius: 8px; padding: 20px; text-align: center; margin-top: 30px; }
            .reconocimiento p { font-size: 1.1em; color: #1e3a8a; margin: 0 0 15px 0; }
            .reconocimiento img { height: 100px; }
            .reconocimiento h3 { font-size: 1.5em; color: #1e3a8a; margin: 10px 0 0 0; }
            .page-break-before { page-break-before: always; margin-top: 0; }
            .page-break-after { page-break-after: always; }

            @media print {
                body { -webkit-print-color-adjust: exact; color-adjust: exact; }
                .report-container { max-width: 100%; margin: 0; }
                .reconocimiento { page-break-inside: avoid; }
                tfoot tr:nth-child(2) { background-color: #ffeaa7 !important; }
                tfoot tr:nth-child(4) { background-color: #a7f3d0 !important; }
            }
        </style>
    </head>
    <body onload="window.print()">
        <div class="report-container">
            <div class="report-header">
                <div class="logos">
                    <img src="https://i.imgur.com/SPUsJKc.png" alt="Logo No Riesgos" class="logo-nr">
                    <img src="https://i.imgur.com/NR7qOV4.png" alt="Logo GNP" class="logo-gnp">
                </div>
                <div class="titulo">
                    <h1 style="margin:0;"><?php echo esc_html( $titulo_reporte ); ?></h1>
                </div>
            </div>

            <!-- Tabla Mensual (Hoja 1) -->
            <h2><?php echo 'Standing Mensual (' . $meses_es[$mes] . ' ' . $anio . ')'; ?></h2>
            <table class="page-break-after">
                <thead>
                    <tr>
                        <th class="rank">#</th>
                        <th>Agente / Supervisión</th>
                        <th class="total-solicitudes">Solicitudes</th>
                        <th class="total-prima">Prima total Mensual</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( ! empty($resultados_mes) ) : ?>
                        <?php $rank = 1; $total_prima_mes = 0; $total_solicitudes_mes = 0; ?>
                        <?php foreach ( $resultados_mes as $item ) : ?>
                            <tr>
                                <td class="rank"><?php echo $rank++; ?></td>
                                <td><?php echo esc_html($item->entidad_nombre); ?></td>
                                <td class="total-solicitudes"><?php echo esc_html($item->total_solicitudes); ?></td>
                                <td class="total-prima">$<?php echo esc_html(number_format($item->total_prima, 2)); ?></td>
                            </tr>
                            <?php $total_prima_mes += $item->total_prima; $total_solicitudes_mes += $item->total_solicitudes; ?>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <tr><td colspan="4" style="text-align: center;">No se encontraron registros para este mes.</td></tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="2">TOTALES</td>
                        <td class="total-solicitudes"><?php echo esc_html($total_solicitudes_mes); ?></td>
                        <td class="total-prima">$<?php echo esc_html(number_format($total_prima_mes, 2)); ?></td>
                    </tr>
                    <?php if ($aesa_mes_solicitudes > 0 || $aesa_mes_prima > 0) : ?>
                    <tr style="background-color: #ffeaa7; color: #78350f;">
                        <td colspan="2">MONTO DE AESA MENSUAL</td>
                        <td class="total-solicitudes"><?php echo esc_html($aesa_mes_solicitudes); ?></td>
                        <td class="total-prima">$<?php echo esc_html(number_format($aesa_mes_prima, 2)); ?></td>
                    </tr>
                    <?php endif; ?>
                </tfoot>
            </table>
            
            <!-- Tabla Acumulado Anual (Hoja 2) -->
            <h2 class="page-break-before"><?php echo 'Standing Acumulado (Enero - ' . $meses_es[$mes] . ' ' . $anio . ')'; ?></h2>
            <table class="page-break-after">
                <thead>
                    <tr>
                        <th class="rank">#</th>
                        <th>Agente / Supervisión</th>
                        <th class="total-solicitudes">Solicitudes</th>
                        <th class="total-prima">Prima total Acumulada</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( ! empty($resultados_anual) ) : ?>
                        <?php $rank_anual = 1; $total_prima_anual = 0; $total_solicitudes_anual = 0; ?>
                        <?php foreach ( $resultados_anual as $item_anual ) : ?>
                            <tr>
                                <td class="rank"><?php echo $rank_anual++; ?></td>
                                <td><?php echo esc_html($item_anual->entidad_nombre); ?></td>
                                <td class="total-solicitudes"><?php echo esc_html($item_anual->total_solicitudes); ?></td>
                                <td class="total-prima">$<?php echo esc_html(number_format($item_anual->total_prima, 2)); ?></td>
                            </tr>
                            <?php $total_prima_anual += $item_anual->total_prima; $total_solicitudes_anual += $item_anual->total_solicitudes; ?>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <tr><td colspan="4" style="text-align: center;">No se encontraron registros para este período.</td></tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="2">TOTALES ACUMULADOS</td>
                        <td class="total-solicitudes"><?php echo esc_html($total_solicitudes_anual); ?></td>
                        <td class="total-prima">$<?php echo esc_html(number_format($total_prima_anual, 2)); ?></td>
                    </tr>
                    <?php if ($aesa_acumulado_solicitudes > 0 || $aesa_acumulado_prima > 0) : ?>
                    <tr style="background-color: #a7f3d0; color: #065f46;">
                        <td colspan="2">MONTO DE AESA ACUMULADO</td>
                        <td class="total-solicitudes"><?php echo esc_html($aesa_acumulado_solicitudes); ?></td>
                        <td class="total-prima">$<?php echo esc_html(number_format($aesa_acumulado_prima, 2)); ?></td>
                    </tr>
                    <?php endif; ?>
                </tfoot>
            </table>

            <!-- Reconocimiento (Hoja 3) -->
            <?php if ( ! empty($resultados_mes) && $resultados_mes[0]->total_prima > 0 ) : ?>
                <div class="reconocimiento page-break-before">
                    <p>No Riesgos reconoce a <strong><?php echo esc_html($ganador_nombre); ?></strong> por obtener el 1er lugar en prima durante el mes de <?php echo esc_html( $meses_es[$mes] . ' ' . $anio ); ?></p>
                    <img src="https://i.imgur.com/Ei3dgrc.png" alt="Medalla 1er Lugar">
                    <h3>¡Felicidades!</h3>
                </div>
            <?php endif; ?>

            <div class="report-footer">
                Reporte Generado por Invertis CRM
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}
add_action( 'admin_post_invertis_crm_generar_reporte_ventas_mensual', 'invertis_crm_handle_reporte_ventas_mensual' );

/**
 * CÓDIGO PARA *GENERAR* EL REPORTE DE VENTAS SEMANAL (TIPO EXCEL)
 */
function invertis_crm_handle_reporte_ventas_semanal() {
    if ( ! isset($_POST['invertis_crm_reporte_ventas_semanal_nonce_field']) || ! wp_verify_nonce( $_POST['invertis_crm_reporte_ventas_semanal_nonce_field'], 'invertis_crm_reporte_ventas_semanal_nonce' ) ) {
        wp_die('Error de seguridad.');
    }
    if ( ! current_user_can('manage_options') ) {
        wp_die('No tienes permisos para esta acción.');
    }

    global $wpdb;

    $filtro_anio = isset($_POST['reporte_semanal_anio']) && !empty($_POST['reporte_semanal_anio']) ? intval($_POST['reporte_semanal_anio']) : 0;
    $filtro_mes = isset($_POST['reporte_semanal_mes']) && !empty($_POST['reporte_semanal_mes']) ? intval($_POST['reporte_semanal_mes']) : 0;
    $filtro_semana = isset($_POST['reporte_semanal_semana']) && !empty($_POST['reporte_semanal_semana']) ? intval($_POST['reporte_semanal_semana']) : 0;
    
    $titulo_personalizado = sanitize_text_field($_POST['reporte_titulo_semanal']);
    $titulo_reporte = $titulo_personalizado ? $titulo_personalizado : 'Reporte de Ventas Semanal';

    $tabla_ventas = $wpdb->prefix . 'ventas_semanal';
    $tabla_posts = $wpdb->prefix . 'posts';
    
    $sql = "SELECT 
                v.entidad_id, 
                v.dependencia_id,
                ent.post_title AS entidad_nombre,
                dep.post_title AS dependencia_nombre,
                SUM(v.cantidad_polizas) AS total_polizas,
                SUM(v.prima_anualizada + v.prima_excedente) AS total_prima
             FROM {$tabla_ventas} v
             LEFT JOIN {$tabla_posts} ent ON v.entidad_id = ent.ID
             LEFT JOIN {$tabla_posts} dep ON v.dependencia_id = dep.ID
             WHERE 1=1";
    
    $params = [];
    if ( $filtro_anio > 0 ) { $sql .= " AND v.anio = %d"; $params[] = $filtro_anio; }
    if ( $filtro_mes > 0 ) { $sql .= " AND v.mes = %d"; $params[] = $filtro_mes; }
    if ( $filtro_semana > 0 ) { $sql .= " AND v.semana = %d"; $params[] = $filtro_semana; }

    $sql .= " GROUP BY v.entidad_id, v.dependencia_id";
    
    $query = invertis_crm_prepare_sql( $sql, $params );
    $resultados = $wpdb->get_results( $query );
$data_pivot = []; 
    $entidades_map = []; 
    $dependencias_activas = []; 
    
    $totales_entidad = []; 
    $totales_dependencia = []; 
    $gran_total_prima = 0;
    $gran_total_polizas = 0;

    foreach ($resultados as $row) {
        $ent_id = $row->entidad_id;
        $dep_id = $row->dependencia_id;
        $prima = (float) $row->total_prima;
        $polizas = (int) $row->total_polizas;

        $data_pivot[$ent_id][$dep_id] = [
            'prima' => $prima,
            'polizas' => $polizas,
        ];

        if ( ! isset($entidades_map[$ent_id]) ) {
            $entidades_map[$ent_id] = $row->entidad_nombre;
        }
        if ( ! isset($dependencias_activas[$dep_id]) && $prima > 0 ) {
            $dependencias_activas[$dep_id] = $row->dependencia_nombre;
        }

        if ( ! isset($totales_entidad[$ent_id]) ) $totales_entidad[$ent_id] = ['prima' => 0, 'polizas' => 0];
        $totales_entidad[$ent_id]['prima'] += $prima;
        $totales_entidad[$ent_id]['polizas'] += $polizas;

        if ( ! isset($totales_dependencia[$dep_id]) ) $totales_dependencia[$dep_id] = ['prima' => 0, 'polizas' => 0];
        $totales_dependencia[$dep_id]['prima'] += $prima;
        $totales_dependencia[$dep_id]['polizas'] += $polizas;

        $gran_total_prima += $prima;
        $gran_total_polizas += $polizas;
    }
    
    $orden_dependencias_nombres = [
        'SEIEM', 'SEPH', 'COBAEM', 'GOB CDMX', 'IMSS QUERETARO', 
        'IMSS HIDALGO', 'GOB OAXACA', 'GOB MICHOACAN', 'UAQ', 'BANCARIO'
    ];
    
    $dependencias_ordenadas = [];
    foreach ($orden_dependencias_nombres as $nombre_dep) {
        $dep_id = array_search($nombre_dep, $dependencias_activas);
        if ($dep_id !== false) {
            $dependencias_ordenadas[$dep_id] = $nombre_dep;
        }
    }
    
    foreach ($dependencias_activas as $dep_id => $dep_nombre) {
        if ( ! isset($dependencias_ordenadas[$dep_id]) ) {
            $dependencias_ordenadas[$dep_id] = $dep_nombre;
        }
    }

    uasort($totales_entidad, function($a, $b) {
        return $b['prima'] <=> $a['prima'];
    });

    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title><?php echo esc_html($titulo_reporte); ?></title>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.2; font-size: 10px; }
            .report-container { width: 100%; margin: 20px auto; }
            h1 { text-align: center; color: #000; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
            th, td { border: 1px solid #000; padding: 5px; text-align: center; height: 15px; }
            
            th { background-color: #dbeafe; color: #1e3a8a; font-size: 11px; }
            .col-entidad { width: 15%; text-align: left; background-color: #f4f4f4; }
            .col-prima { width: 6%; } 
            .col-polizas { background-color: #f9f9f9; width: 3%; }
            .total-row { background-color: #dbeafe; font-weight: bold; color: #1e3a8a; }

            .report-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0d47a1; padding-bottom: 10px; margin-bottom: 20px; }
            .report-header .logos { display: flex; gap: 15px; align-items: center; }
            .report-header img.logo-nr { height: 60px; }
            .report-header .titulo { text-align: right; }
            .report-footer { text-align: center; font-size: 0.9em; color: #999; margin-top: 30px; border-top: 1px solid #ccc; padding-top: 10px; }
            
            @media print {
                body { -webkit-print-color-adjust: exact; color-adjust: exact; }
                .report-container { max-width: 100%; margin: 0; }
            }
        </style>
    </head>
    <body onload="window.print()">
        <div class="report-container">
            
            <div class="report-header">
                <div class="logos">
                    <img src="https://i.imgur.com/bds23Pr.png" alt="Logo No Riesgos" class="logo-nr">
                </div>
                <div class="titulo">
                    <h1 style="margin:0;"><?php echo esc_html($titulo_reporte); ?></h1>
                </div>
            </div>

            <table>
                <thead>
                    <tr>
                        <th class="col-entidad" rowspan="2">ENROLLER</th>
                        <?php foreach ($dependencias_ordenadas as $dep_id => $dep_nombre) : ?>
                            <th colspan="2"><?php echo esc_html($dep_nombre); ?></th>
                        <?php endforeach; ?>
                        <th colspan="2">TOTALES</th>
                    </tr>
                    <tr>
                        <?php foreach ($dependencias_ordenadas as $dep_id => $dep_nombre) : ?>
                            <th class="col-prima">PRIMA</th>
                            <th class="col-polizas">POL</th>
                        <?php endforeach; ?>
                        <th class="col-prima">PRIMA</th>
                        <th class="col-polizas">POL</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($totales_entidad as $ent_id => $totales) : 
                        if ($totales['prima'] <= 0) continue;
                        $ent_nombre = $entidades_map[$ent_id];
                    ?>
                        <tr>
                            <td class="col-entidad"><?php echo esc_html($ent_nombre); ?></td>
                            <?php foreach ($dependencias_ordenadas as $dep_id => $dep_nombre) : 
                                $prima = $data_pivot[$ent_id][$dep_id]['prima'] ?? 0;
                                $polizas = $data_pivot[$ent_id][$dep_id]['polizas'] ?? 0;
                            ?>
                                <td class="col-prima"><?php echo ($prima > 0) ? '$' . number_format($prima, 2) : ''; ?></td>
                                <td class="col-polizas"><?php echo ($polizas > 0) ? $polizas : ''; ?></td>
                            <?php endforeach; ?>
                            <td class="col-prima total-row">$<?php echo number_format($totales['prima'], 2); ?></td>
                            <td class="col-polizas total-row"><?php echo $totales['polizas']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="total-row">
                        <td class="col-entidad">TOTALES</td>
                        <?php foreach ($dependencias_ordenadas as $dep_id => $dep_nombre) : 
                            $prima_dep = $totales_dependencia[$dep_id]['prima'] ?? 0;
                            $polizas_dep = $totales_dependencia[$dep_id]['polizas'] ?? 0;
                        ?>
                            <td class="col-prima">$<?php echo number_format($prima_dep, 2); ?></td>
                            <td class="col-polizas"><?php echo $polizas_dep; ?></td>
                        <?php endforeach; ?>
                        <td class="col-prima">$<?php echo number_format($gran_total_prima, 2); ?></td>
                        <td class="col-polizas"><?php echo $gran_total_polizas; ?></td>
                    </tr>
                </tfoot>
            </table>
            
            <div class="report-footer">
                Reporte Generado por Invertis CRM
            </div>

        </div>
    </body>
    </html>
    <?php
    exit;
}
add_action( 'admin_post_invertis_crm_generar_reporte_ventas_semanal', 'invertis_crm_handle_reporte_ventas_semanal' );
?>