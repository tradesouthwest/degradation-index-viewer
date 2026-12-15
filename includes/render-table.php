<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Safely read and decode top_cities_degradation.json from disk.
 */
function div_load_json_dataset( string $file_path ) {
	if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
		return new WP_Error(
			'div_missing_json',
			__( 'Degradation dataset not found. Ensure the monthly ingestion pipeline has generated top_cities_degradation.json.', 'degradation-index-viewer' )
		);
	}

	$raw = file_get_contents( $file_path );
	if ( false === $raw ) {
		return new WP_Error(
			'div_read_error',
			__( 'Unable to read top_cities_degradation.json.', 'degradation-index-viewer' )
		);
	}

	$decoded = json_decode( $raw, true );
	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) || empty( $decoded['hotspots'] ) ) {
		return new WP_Error(
			'div_invalid_json',
			__( 'Degradation dataset is malformed or empty.', 'degradation-index-viewer' )
		);
	}

	return $decoded;
}

/**
 * Generate a lightweight inline SVG sparkline from a numeric 12-month array.
 */
function div_build_sparkline_svg( array $points ): string {
	$clean = array_values( array_filter( $points, 'is_numeric' ) );
	$count = count( $clean );

	if ( $count < 2 ) {
		return '<span class="div-muted">Insufficient history</span>';
	}

	$width  = 160;
	$height = 36;
	$pad    = 4;
	$min    = min( $clean );
	$max    = max( $clean );
	$range  = ( $max - $min ) > 0 ? ( $max - $min ) : 1;

	$coords = array();
	foreach ( $clean as $i => $val ) {
		$x        = $pad + ( ( $width - 2 * $pad ) * ( $i / ( $count - 1 ) ) );
		$y        = ( $height - $pad ) - ( ( ( $val - $min ) / $range ) * ( $height - 2 * $pad ) );
		$coords[] = round( $x, 1 ) . ',' . round( $y, 1 );
	}

	$last_xy = explode( ',', end( $coords ) );

	return sprintf(
		'<svg class="div-sparkline" viewBox="0 0 %1$d %2$d" width="%1$d" height="%2$d" role="img" aria-label="12-month telemetry trend">' .
		'<polyline fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" points="%3$s" />' .
		'<circle cx="%4$s" cy="%5$s" r="2.8" fill="currentColor" />' .
		'</svg>',
		$width,
		$height,
		esc_attr( implode( ' ', $coords ) ),
		esc_attr( $last_xy[0] ),
		esc_attr( $last_xy[1] )
	);
}

/**
 * Render the complete telemetry header, filter bar, and expandable data table.
 */
function div_render_dashboard_html( array $data, string $json_url ): string {
	$hotspots    = $data['hotspots'];
	$updated_ts  = strtotime( $data['generated_at'] ?? '' );
	$updated_str = $updated_ts ? gmdate( 'M j, Y · H:i', $updated_ts ) . ' UTC' : 'Unknown';

	// Collect unique drivers for filter pills
	$drivers = array();
	foreach ( $hotspots as $row ) {
		$slug  = sanitize_key( $row['driver_slug'] ?? 'other' );
		$label = sanitize_text_field( $row['driver_label'] ?? 'Other' );
		if ( ! isset( $drivers[ $slug ] ) ) {
			$drivers[ $slug ] = $label;
		}
	}

	ob_start();
	?>
	<section class="div-wrapper" aria-label="Global Environmental Degradation Index">
		<!-- Telemetry Status Bar -->
		<header class="div-telemetry-bar">
			<div class="div-telemetry-meta">
				<span class="div-status-dot" aria-hidden="true"></span>
				<span><strong>Last Cron Sync:</strong> <?php echo esc_html( $updated_str ); ?></span>
				<span class="div-sep" aria-hidden="true">|</span>
				<span><strong>Tracked Zones:</strong> <?php echo esc_html( (string) count( $hotspots ) ); ?></span>
			</div>
			<div class="div-telemetry-actions">
				<a class="div-json-link" href="<?php echo esc_url( $json_url ); ?>" download="top_cities_degradation.json">
					Download Raw JSON &darr;
				</a>
			</div>
		</header>

		<!-- Client-Side Filter & Search Controls -->
		<div class="div-controls">
			<div class="div-filter-group" role="group" aria-label="Filter by degradation driver">
				<button type="button" class="div-pill is-active" data-driver="all">All Hotspots</button>
				<?php foreach ( $drivers as $slug => $label ) : ?>
					<button type="button" class="div-pill" data-driver="<?php echo esc_attr( $slug ); ?>">
						<?php echo esc_html( $label ); ?>
					</button>
				<?php endforeach; ?>
			</div>

			<div class="div-search-box">
				<label for="div-search-input" class="screen-reader-text">Search hotspot or sensor</label>
				<input
					type="search"
					id="div-search-input"
					class="div-search-input"
					placeholder="Filter region, country, or satellite..."
				/>
			</div>
		</div>

		<!-- Core Scannable Data Table -->
		<div class="div-table-scroll">
			<table class="div-table" id="div-index-table">
				<thead>
					<tr>
						<th scope="col" class="div-col-rank" data-sort="rank">Rank</th>
						<th scope="col" data-sort="name">Hotspot / Region</th>
						<th scope="col" data-sort="driver">Primary Driver</th>
						<th scope="col" class="div-num" data-sort="metric">Primary Metric</th>
						<th scope="col" class="div-num" data-sort="delta">30-Day &Delta;</th>
						<th scope="col" data-sort="source">Dataset / Sensor</th>
						<th scope="col" class="div-col-action"><span class="screen-reader-text">Inspect</span></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $hotspots as $index => $row ) :
						$row_id       = sanitize_html_class( $row['id'] ?? 'row-' . $index );
						$rank         = (int) ( $row['rank'] ?? ( $index + 1 ) );
						$name         = sanitize_text_field( $row['name'] ?? 'Unknown' );
						$country      = sanitize_text_field( $row['country'] ?? '' );
						$driver_slug  = sanitize_key( $row['driver_slug'] ?? 'other' );
						$driver_label = sanitize_text_field( $row['driver_label'] ?? 'Other' );
						$metric_val   = (float) ( $row['metric_value'] ?? 0 );
						$metric_unit  = sanitize_text_field( $row['metric_unit'] ?? '' );
						$delta        = (float) ( $row['delta_30d_pct'] ?? 0 );
						$source_name  = sanitize_text_field( $row['source_name'] ?? '' );
						$sensor       = sanitize_text_field( $row['sensor'] ?? '' );
						$catalog_url  = esc_url( $row['catalog_url'] ?? '#' );
						$notes        = sanitize_text_field( $row['notes'] ?? '' );
						$bbox         = is_array( $row['bbox'] ?? null ) ? $row['bbox'] : array();
						$bbox_str     = count( $bbox ) === 4
							? sprintf( '[%.2f, %.2f, %.2f, %.2f]', $bbox[0], $bbox[1], $bbox[2], $bbox[3] )
							: 'N/A';
						$history      = is_array( $row['history_12m'] ?? null ) ? $row['history_12m'] : array();

						$formatted_val = ( floor( $metric_val ) === $metric_val )
							? number_format( $metric_val, 0 )
							: number_format( $metric_val, 1 );

						$delta_prefix = $delta > 0 ? '+' : '';
						$delta_class  = $delta > 0 ? 'div-delta--up' : ( $delta < 0 ? 'div-delta--down' : 'div-delta--flat' );
						$search_blob  = strtolower( $name . ' ' . $country . ' ' . $driver_label . ' ' . $source_name . ' ' . $sensor );
						?>
						<tr
							class="div-row"
							data-row-id="<?php echo esc_attr( $row_id ); ?>"
							data-driver="<?php echo esc_attr( $driver_slug ); ?>"
							data-search="<?php echo esc_attr( $search_blob ); ?>"
							data-rank="<?php echo esc_attr( (string) $rank ); ?>"
							data-name="<?php echo esc_attr( strtolower( $name ) ); ?>"
							data-metric="<?php echo esc_attr( (string) $metric_val ); ?>"
							data-delta="<?php echo esc_attr( (string) $delta ); ?>"
						>
							<td class="div-col-rank">
								<span class="div-rank-badge"><?php echo esc_html( str_pad( (string) $rank, 2, '0', STR_PAD_LEFT ) ); ?></span>
							</td>
							<td>
								<strong class="div-region-name"><?php echo esc_html( $name ); ?></strong>
								<?php if ( $country ) : ?>
									<span class="div-country-name"><?php echo esc_html( $country ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<span class="div-driver-tag div-driver--<?php echo esc_attr( $driver_slug ); ?>">
									<?php echo esc_html( $driver_label ); ?>
								</span>
							</td>
							<td class="div-num">
								<strong class="div-metric-val"><?php echo esc_html( $formatted_val ); ?></strong>
								<span class="div-metric-unit"><?php echo esc_html( $metric_unit ); ?></span>
							</td>
							<td class="div-num">
								<span class="div-delta <?php echo esc_attr( $delta_class ); ?>">
									<?php echo esc_html( $delta_prefix . number_format( $delta, 1 ) . '%' ); ?>
								</span>
							</td>
							<td>
								<div class="div-source-name"><?php echo esc_html( $source_name ); ?></div>
								<?php if ( $sensor ) : ?>
									<div class="div-sensor-name"><?php echo esc_html( $sensor ); ?></div>
								<?php endif; ?>
							</td>
							<td class="div-col-action">
								<button
									type="button"
									class="div-inspect-btn"
									aria-expanded="false"
									aria-controls="drawer-<?php echo esc_attr( $row_id ); ?>"
								>
									Inspect <span class="div-chevron" aria-hidden="true">&#9662;</span>
								</button>
							</td>
						</tr>

						<!-- Inline Provenance & Sparkline Drawer -->
						<tr class="div-drawer-row" id="drawer-<?php echo esc_attr( $row_id ); ?>" hidden>
							<td colspan="7">
								<div class="div-drawer-grid">
									<div class="div-drawer-block">
										<span class="div-drawer-label">Bounding Box [minLon, minLat, maxLon, maxLat]</span>
										<div class="div-bbox-wrap">
											<code class="div-bbox-code"><?php echo esc_html( $bbox_str ); ?></code>
											<button type="button" class="div-copy-btn" data-copy="<?php echo esc_attr( $bbox_str ); ?>">Copy</button>
										</div>
										<?php if ( $notes ) : ?>
											<p class="div-drawer-notes"><?php echo esc_html( $notes ); ?></p>
										<?php endif; ?>
									</div>

									<div class="div-drawer-block">
										<span class="div-drawer-label">12-Month Trajectory</span>
										<div class="div-sparkline-box">
											<?php echo div_build_sparkline_svg( $history ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										</div>
									</div>

									<div class="div-drawer-block div-drawer-block--link">
										<span class="div-drawer-label">Primary Scientific Archive</span>
										<a href="<?php echo $catalog_url; ?>" target="_blank" rel="noopener noreferrer" class="div-archive-link">
											Verify at <?php echo esc_html( $source_name ); ?> &nearr;
										</a>
									</div>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<p class="div-empty-state" id="div-empty-state" hidden>
			No tracked hotspots match your current filter criteria.
		</p>
	</section>
	<?php
	return (string) ob_get_clean();
}