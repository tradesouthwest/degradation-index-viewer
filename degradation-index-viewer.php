<?php
/**
 * Plugin Name:       Degradation Index Viewer
 * Plugin URI:        https://degradationindex.org
 * Description:       Renders satellite environmental degradation metrics from static JSON snapshots with zero-latency filtering and E-E-A-T provenance drawers.
 * Version:           1.0.0
 * Requires CP:       2.0
 * Requires PHP:      8.0
 * Author:            Degradation Index
 * License:           GPL-2.0-or-later
 * Text Domain:       degradation-index-viewer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIV_VERSION', '1.0.0' );
define( 'DIV_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DIV_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once DIV_PLUGIN_DIR . 'includes/render-table.php';

/**
 * Resolve the path and public URL to top_cities_degradation.json inside wp-content/uploads.
 */
function div_get_json_paths(): array {
	$upload_dir = wp_upload_dir();
	$rel_dir    = '/degradation-index';
	$filename   = '/top_cities_degradation.json';

	return array(
		'dir'  => $upload_dir['basedir'] . $rel_dir,
		'path' => $upload_dir['basedir'] . $rel_dir . $filename,
		'url'  => $upload_dir['baseurl'] . $rel_dir . $filename,
	);
}

/**
 * Create the uploads directory and write an initial seed JSON file on plugin activation
 * if one does not already exist. Your monthly Python cron job will overwrite this file.
 */
function div_activate_plugin(): void {
	$paths = div_get_json_paths();

	if ( ! file_exists( $paths['dir'] ) ) {
		wp_mkdir_p( $paths['dir'] );
	}

	if ( ! file_exists( $paths['path'] ) ) {
		$seed_data = array(
			'schema_version' => '1.0',
			'generated_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'next_scheduled' => gmdate( 'Y-m-01\T00:00:00\Z', strtotime( 'first day of next month' ) ),
			'hotspots'       => array(
				array(
					'rank'           => 1,
					'id'             => 'permian-basin-usa',
					'name'           => 'Permian Basin',
					'country'        => 'USA',
					'driver_slug'    => 'energy-extraction',
					'driver_label'   => 'Energy Extraction',
					'metric_value'   => 412.8,
					'metric_unit'    => 'kt CH4 / mo',
					'delta_30d_pct'  => 6.4,
					'severity'       => 'critical',
					'source_name'    => 'US GHG Center (STAC)',
					'sensor'         => 'EMIT / TROPOMI',
					'bbox'           => array( -105.0, 31.0, -101.0, 34.0 ),
					'catalog_url'    => 'https://earth.gov/ghgcenter',
					'history_12m'    => array( 361.0, 365.4, 370.2, 368.9, 374.1, 380.0, 385.5, 391.2, 389.0, 395.4, 388.0, 412.8 ),
					'notes'          => 'Elevated point-source methane plumes detected across Delaware and Midland sub-basins.'
				),
				array(
					'rank'           => 2,
					'id'             => 'mato-grosso-bra',
					'name'           => 'Mato Grosso',
					'country'        => 'Brazil',
					'driver_slug'    => 'cattle-methane',
					'driver_label'   => 'Cattle / Methane',
					'metric_value'   => 389.1,
					'metric_unit'    => 'ppb CH4 anomaly',
					'delta_30d_pct'  => 4.1,
					'severity'       => 'high',
					'source_name'    => 'NASA EMIT',
					'sensor'         => 'ISS Imaging Spectrometer',
					'bbox'           => array( -61.5, -18.0, -50.5, -9.0 ),
					'catalog_url'    => 'https://earth.jpl.nasa.gov/emit/',
					'history_12m'    => array( 340.2, 345.0, 348.8, 352.1, 355.0, 360.4, 364.2, 369.0, 371.5, 375.8, 373.8, 389.1 ),
					'notes'          => 'Biogenic methane enhancement correlated with intensive pastureland expansion.'
				),
				array(
					'rank'           => 3,
					'id'             => 'riau-province-idn',
					'name'           => 'Riau Province',
					'country'        => 'Indonesia',
					'driver_slug'    => 'palm-deforestation',
					'driver_label'   => 'Palm Oil / Forest',
					'metric_value'   => 18450,
					'metric_unit'    => 'ha tree cover loss',
					'delta_30d_pct'  => 2.9,
					'severity'       => 'high',
					'source_name'    => 'NASA MODIS Land Cover',
					'sensor'         => 'Terra / Aqua MODIS',
					'bbox'           => array( 100.0, -1.0, 103.5, 3.0 ),
					'catalog_url'    => 'https://modis.gsfc.nasa.gov/data/dataprod/mod12.php',
					'history_12m'    => array( 14200, 14800, 15100, 14950, 15600, 16100, 16400, 16900, 17300, 17800, 17930, 18450 ),
					'notes'          => 'Peatland drainage and canopy loss concentrated along eastern coastal concessions.'
				),
				array(
					'rank'           => 4,
					'id'             => 'shanxi-province-chn',
					'name'           => 'Shanxi Province',
					'country'        => 'China',
					'driver_slug'    => 'industrial-coal',
					'driver_label'   => 'Industrial Coal',
					'metric_value'   => 1120.5,
					'metric_unit'    => 'kt CO2 / mo',
					'delta_30d_pct'  => -1.2,
					'severity'       => 'elevated',
					'source_name'    => 'ODIAC / Vulcan',
					'sensor'         => 'OCO-2 / VIIRS Nightlights',
					'bbox'           => array( 110.0, 34.5, 114.5, 40.5 ),
					'catalog_url'    => 'https://db.cger.nies.go.jp/dataset/ODIAC/',
					'history_12m'    => array( 1190.0, 1185.2, 1160.4, 1140.0, 1135.8, 1150.2, 1168.0, 1175.4, 1160.1, 1142.0, 1134.1, 1120.5 ),
					'notes'          => 'Slight seasonal dip in thermal coal power plant combustion plumes.'
				),
			),
		);

		file_put_contents(
			$paths['path'],
			wp_json_encode( $seed_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
		);
	}
}
register_activation_hook( __FILE__, 'div_activate_plugin' );

/**
 * Register frontend styles and scripts (enqueued only when shortcode renders).
 */
function div_register_assets(): void {
	wp_register_style(
		'div-index-table',
		DIV_PLUGIN_URL . 'assets/css/index-table.css',
		array(),
		DIV_VERSION
	);

	wp_register_script(
		'div-index-table',
		DIV_PLUGIN_URL . 'assets/js/index-table.js',
		array(),
		DIV_VERSION,
		true
	);
}
add_action( 'wp_enqueue_scripts', 'div_register_assets' );

/**
 * Primary Shortcode: [degradation_index]
 */
function div_shortcode_index( $atts ): string {
	wp_enqueue_style( 'div-index-table' );
	wp_enqueue_script( 'div-index-table' );

	$paths = div_get_json_paths();
	$data  = div_load_json_dataset( $paths['path'] );

	if ( is_wp_error( $data ) ) {
		return '<div class="div-notice div-notice--error">' . esc_html( $data->get_error_message() ) . '</div>';
	}

	return div_render_dashboard_html( $data, $paths['url'] );
}
add_shortcode( 'degradation_index', 'div_shortcode_index' );

/**
 * Metadata Shortcode: [degradation_meta field="generated_at"]
 * Useful on the About / Methodology page to display live sync timestamps.
 */
function div_shortcode_meta( $atts ): string {
	$atts = shortcode_atts(
		array(
			'field' => 'generated_at',
		),
		$atts,
		'degradation_meta'
	);

	$paths = div_get_json_paths();
	$data  = div_load_json_dataset( $paths['path'] );

	if ( is_wp_error( $data ) ) {
		return esc_html__( 'Unavailable', 'degradation-index-viewer' );
	}

	switch ( $atts['field'] ) {
		case 'count':
			return esc_html( (string) count( $data['hotspots'] ?? array() ) );
		case 'json_url':
			return esc_url( $paths['url'] );
		case 'next_scheduled':
			$ts = strtotime( $data['next_scheduled'] ?? '' );
			return $ts ? esc_html( gmdate( 'M j, Y', $ts ) ) : esc_html__( '1st of Month', 'degradation-index-viewer' );
		case 'generated_at':
		default:
			$ts = strtotime( $data['generated_at'] ?? '' );
			return $ts ? esc_html( gmdate( 'M j, Y · H:i', $ts ) . ' UTC' ) : esc_html__( 'Pending Sync', 'degradation-index-viewer' );
	}
}
add_shortcode( 'degradation_meta', 'div_shortcode_meta' );