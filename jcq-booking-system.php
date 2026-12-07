<?php
/**
 * Plugin Name: JCQ Booking System
 * Description: White-label appointment & consultation booking system for WordPress with live slot availability, double-booking prevention, email alerts, and [jcq_booking] shortcode.
 * Version: 1.1.0
 * Author: JCQ Digital
 * Author URI: https://jcqdigital.com/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JCQ_Booking_System {
	const OPT_KEY    = 'jcq_booking_settings';
	const DB_VERSION = '1.0.0';

	public static function init(): void {
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_jcq_booking_status', array( __CLASS__, 'handle_admin_status' ) );
		add_action( 'admin_post_jcq_booking_test_email', array( __CLASS__, 'handle_test_email' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_shortcode( 'jcq_booking', array( __CLASS__, 'render_shortcode' ) );
	}

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'jcq_bookings';
	}

	public static function activate(): void {
		global $wpdb;
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			ref_code varchar(20) NOT NULL,
			service varchar(190) NOT NULL,
			booking_date date NOT NULL,
			time_slot varchar(40) NOT NULL,
			customer_name varchar(140) NOT NULL,
			customer_email varchar(190) NOT NULL,
			customer_phone varchar(60) DEFAULT '',
			notes text,
			status varchar(24) NOT NULL DEFAULT 'pending',
			created_at datetime NOT NULL,
			PRIMARY KEY (id),
			KEY booking_date_slot (booking_date, time_slot),
			KEY status (status)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( 'jcq_booking_db_version', self::DB_VERSION );
	}

	public static function ensure_table(): void {
		if ( get_option( 'jcq_booking_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}
	}

	public static function defaults(): array {
		$admin_email = get_option( 'admin_email' ) ?: 'john@jcqdigital.com';
		return array(
			'brand_name'              => 'JCQ Digital',
			'heading'                 => 'Book a Consultation',
			'subheading'              => 'Pick a service, choose an available date & time slot, and receive instant confirmation.',
			'primary_color'           => '#112d27',
			'accent_color'            => '#cfff63',
			'accent_ink'              => '#0b1513',
			'notify_email'            => $admin_email,
			'notify_cc'               => '',
			'email_from_name'         => 'JCQ Digital',
			'email_from_address'      => $admin_email,
			'notify_admin_enabled'    => 1,
			'notify_customer_enabled' => 1,
			'notify_status_enabled'   => 1,
			'admin_email_subject'     => '[{brand_name} New Booking] {ref} — {service} ({date} {slot})',
			'admin_email_body'        => "New Booking Received\n\nRef: {ref}\nService: {service}\nDate: {date}\nTime: {slot}\nName: {name}\nEmail: {email}\nPhone: {phone}\nNotes: {notes}",
			'cust_email_subject'      => '[{brand_name}] Booking Received ({ref})',
			'cust_email_body'         => "Hi {name},\n\nThank you for booking with {brand_name}!\n\nReference: {ref}\nService: {service}\nDate: {date}\nTime: {slot}\n\nWe will confirm your appointment shortly.",
			'status_email_subject'    => '[{brand_name}] Booking {status} ({ref})',
			'status_email_body'       => "Hi {name},\n\nYour booking ({ref}) for {service} on {date} at {slot} has been updated to: {status}.\n\nThank you,\n{brand_name}",
			'services'                => "New Website Discovery Call | 30 mins | Free\nWebsite Redesign Audit | 30 mins | Free\n24/7 AI Chatbot Setup | 30 mins | ₱2,500 Add-On",
			'days'                    => array( '1', '2', '3', '4', '5', '6' ), // 1=Mon .. 7=Sun
			'slots'                   => "09:00 AM\n10:30 AM\n01:30 PM\n03:00 PM\n04:30 PM",
			'max_per_slot'            => 1,
		);
	}

	public static function get_settings(): array {
		$saved = get_option( self::OPT_KEY, array() );
		$s     = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		if ( ! is_array( $s['days'] ) ) {
			$s['days'] = array( '1', '2', '3', '4', '5' );
		}
		return $s;
	}

	public static function add_admin_menu(): void {
		add_menu_page(
			'JCQ Bookings',
			'Bookings',
			'manage_options',
			'jcq-booking-system',
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-calendar-alt',
			26
		);
	}

	public static function register_settings(): void {
		register_setting( 'jcq_booking_group', self::OPT_KEY, array( __CLASS__, 'sanitize_settings' ) );
	}

	public static function sanitize_settings( $input ): array {
		$d   = self::defaults();
		$out = self::get_settings();
		$tab = sanitize_key( $input['_jcq_tab'] ?? 'settings' );

		if ( 'notifications' === $tab ) {
			$out['notify_email']            = sanitize_email( $input['notify_email'] ?? $out['notify_email'] ) ?: $d['notify_email'];
			$cc_raw                         = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) ( $input['notify_cc'] ?? '' ) ) ) ) );
			$out['notify_cc']               = implode( ', ', $cc_raw );
			$out['email_from_name']         = sanitize_text_field( $input['email_from_name'] ?? $out['email_from_name'] ) ?: $out['brand_name'];
			$out['email_from_address']      = sanitize_email( $input['email_from_address'] ?? $out['email_from_address'] ) ?: $d['email_from_address'];
			$out['notify_admin_enabled']    = ! empty( $input['notify_admin_enabled'] ) ? 1 : 0;
			$out['notify_customer_enabled'] = ! empty( $input['notify_customer_enabled'] ) ? 1 : 0;
			$out['notify_status_enabled']   = ! empty( $input['notify_status_enabled'] ) ? 1 : 0;
			$out['admin_email_subject']     = sanitize_text_field( $input['admin_email_subject'] ?? $d['admin_email_subject'] ) ?: $d['admin_email_subject'];
			$out['admin_email_body']        = sanitize_textarea_field( $input['admin_email_body'] ?? $d['admin_email_body'] ) ?: $d['admin_email_body'];
			$out['cust_email_subject']      = sanitize_text_field( $input['cust_email_subject'] ?? $d['cust_email_subject'] ) ?: $d['cust_email_subject'];
			$out['cust_email_body']         = sanitize_textarea_field( $input['cust_email_body'] ?? $d['cust_email_body'] ) ?: $d['cust_email_body'];
			$out['status_email_subject']    = sanitize_text_field( $input['status_email_subject'] ?? $d['status_email_subject'] ) ?: $d['status_email_subject'];
			$out['status_email_body']       = sanitize_textarea_field( $input['status_email_body'] ?? $d['status_email_body'] ) ?: $d['status_email_body'];
			return $out;
		}

		$out['brand_name']    = sanitize_text_field( $input['brand_name'] ?? $d['brand_name'] );
		$out['heading']       = sanitize_text_field( $input['heading'] ?? $d['heading'] );
		$out['subheading']    = sanitize_text_field( $input['subheading'] ?? $d['subheading'] );
		$out['primary_color'] = sanitize_hex_color( $input['primary_color'] ?? $d['primary_color'] ) ?: $d['primary_color'];
		$out['accent_color']  = sanitize_hex_color( $input['accent_color'] ?? $d['accent_color'] ) ?: $d['accent_color'];
		$out['accent_ink']    = sanitize_hex_color( $input['accent_ink'] ?? $d['accent_ink'] ) ?: $d['accent_ink'];
		if ( ! empty( $input['notify_email'] ) ) {
			$out['notify_email'] = sanitize_email( $input['notify_email'] ) ?: $out['notify_email'];
		}
		$out['services']      = sanitize_textarea_field( $input['services'] ?? $d['services'] );
		$out['slots']         = sanitize_textarea_field( $input['slots'] ?? $d['slots'] );
		$out['max_per_slot']  = max( 1, min( 20, (int) ( $input['max_per_slot'] ?? 1 ) ) );
		$days                 = is_array( $input['days'] ?? null ) ? array_map( 'strval', $input['days'] ) : array();
		$out['days']          = array_values( array_intersect( $days, array( '1', '2', '3', '4', '5', '6', '7' ) ) );
		return $out;
	}

	private static function format_email_text( string $tpl, array $vars ): string {
		$search  = array();
		$replace = array();
		foreach ( $vars as $k => $v ) {
			$search[]  = '{' . $k . '}';
			$replace[] = (string) $v;
		}
		return str_replace( $search, $replace, $tpl );
	}

	private static function build_mail_headers( array $s, string $reply_to = '', bool $include_cc = false ): array {
		$headers = array();
		$from_name = trim( (string) ( $s['email_from_name'] ?: $s['brand_name'] ) );
		$from_addr = sanitize_email( (string) $s['email_from_address'] );
		if ( $from_addr ) {
			$headers[] = 'From: ' . $from_name . ' <' . $from_addr . '>';
		}
		if ( $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}
		if ( $include_cc && ! empty( $s['notify_cc'] ) ) {
			foreach ( explode( ',', $s['notify_cc'] ) as $cc ) {
				$cc = sanitize_email( trim( $cc ) );
				if ( $cc ) {
					$headers[] = 'Cc: ' . $cc;
				}
			}
		}
		return $headers;
	}

	public static function handle_test_email(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}
		check_admin_referer( 'jcq_booking_test_email' );
		$s       = self::get_settings();
		$to      = sanitize_email( (string) ( $_POST['test_to'] ?? $s['notify_email'] ) ) ?: $s['notify_email'];
		$subject = "[{$s['brand_name']}] Test Booking Notification";
		$body    = "This is a test email from JCQ Booking System on " . home_url( '/' ) . ".\n\nYour email notification settings are working.";
		$sent    = wp_mail( $to, $subject, $body, self::build_mail_headers( $s ) );
		wp_safe_redirect( admin_url( 'admin.php?page=jcq-booking-system&tab=notifications&test_sent=' . ( $sent ? '1' : '0' ) ) );
		exit;
	}

	public static function handle_admin_status(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}
		check_admin_referer( 'jcq_booking_status' );
		self::ensure_table();
		global $wpdb;
		$id     = (int) ( $_POST['booking_id'] ?? 0 );
		$status = sanitize_key( $_POST['new_status'] ?? '' );
		if ( $id > 0 && in_array( $status, array( 'pending', 'confirmed', 'completed', 'cancelled' ), true ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table_name() . " WHERE id = %d", $id ) );
			$wpdb->update( self::table_name(), array( 'status' => $status ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
			$s = self::get_settings();
			if ( $row && $row->status !== $status && ! empty( $s['notify_status_enabled'] ) && in_array( $status, array( 'confirmed', 'cancelled' ), true ) ) {
				$vars = array(
					'brand_name' => $s['brand_name'],
					'ref'        => $row->ref_code,
					'service'    => $row->service,
					'date'       => $row->booking_date,
					'slot'       => $row->time_slot,
					'name'       => $row->customer_name,
					'email'      => $row->customer_email,
					'phone'      => $row->customer_phone,
					'notes'      => $row->notes,
					'status'     => ucfirst( $status ),
				);
				$subj = self::format_email_text( $s['status_email_subject'], $vars );
				$body = self::format_email_text( $s['status_email_body'], $vars );
				wp_mail( $row->customer_email, $subj, $body, self::build_mail_headers( $s, $s['notify_email'] ) );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=jcq-booking-system&updated=1' ) );
		exit;
	}

	public static function render_admin_page(): void {
		self::ensure_table();
		global $wpdb;
		$s     = self::get_settings();
		$req_tab = sanitize_key( $_GET['tab'] ?? 'bookings' );
		$tab     = in_array( $req_tab, array( 'settings', 'notifications' ), true ) ? $req_tab : 'bookings';
		$opt   = self::OPT_KEY;
		$table = self::table_name();
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY booking_date DESC, id DESC LIMIT 100" );
		$counts = array( 'pending' => 0, 'confirmed' => 0, 'completed' => 0 );
		foreach ( $rows as $r ) {
			if ( isset( $counts[ $r->status ] ) ) {
				$counts[ $r->status ]++;
			}
		}
		?>
		<style>
		.jcq-bk-adm { max-width: 1180px; margin: 20px 20px 40px 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #0f172a; }
		.jcq-bk-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; background: #112d27; color: #fff; padding: 20px 24px; border-radius: 12px; border-bottom: 4px solid #cfff63; margin-bottom: 18px; }
		.jcq-bk-head h1 { margin: 0; font-size: 20px; font-weight: 700; color: #fff; }
		.jcq-bk-head p { margin: 4px 0 0; font-size: 13px; color: rgba(255,255,255,0.8); }
		.jcq-bk-tabs { display: flex; gap: 8px; margin-bottom: 16px; }
		.jcq-bk-tab { padding: 8px 16px; border-radius: 8px; text-decoration: none; font-weight: 600; font-size: 13.5px; border: 1px solid #cbd5e1; background: #fff; color: #1e293b; }
		.jcq-bk-tab.is-active { background: #112d27; color: #cfff63; border-color: #112d27; }
		.jcq-bk-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; margin-bottom: 16px; box-shadow: 0 1px 2px rgba(15,23,42,0.04); }
		.jcq-bk-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 16px; }
		.jcq-bk-stat { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 16px; }
		.jcq-bk-stat strong { display: block; font-size: 22px; color: #0b1513; }
		.jcq-bk-stat span { font-size: 12px; color: #64748b; font-weight: 600; text-transform: uppercase; }
		.jcq-bk-table { width: 100%; border-collapse: collapse; font-size: 13px; }
		.jcq-bk-table th, .jcq-bk-table td { border-bottom: 1px solid #e2e8f0; padding: 10px 8px; text-align: left; vertical-align: top; }
		.jcq-bk-table th { font-size: 11.5px; text-transform: uppercase; color: #475569; letter-spacing: 0.05em; }
		.jcq-st { display: inline-block; padding: 3px 9px; border-radius: 9999px; font-size: 11.5px; font-weight: 700; text-transform: capitalize; }
		.jcq-st--pending { background: #fef3c7; color: #92400e; }
		.jcq-st--confirmed { background: #dcfce7; color: #166534; }
		.jcq-st--completed { background: #e0e7ff; color: #3730a3; }
		.jcq-st--cancelled { background: #fee2e2; color: #991b1b; }
		.jcq-bk-field { margin-bottom: 14px; }
		.jcq-bk-field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
		.jcq-bk-field input[type="text"], .jcq-bk-field input[type="email"], .jcq-bk-field input[type="number"], .jcq-bk-field textarea { width: 100%; max-width: 680px; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 8px; }
		</style>
		<div class="jcq-bk-adm">
			<div class="jcq-bk-head">
				<div>
					<h1>JCQ Booking System</h1>
					<p>Embed anywhere with shortcode <code>[jcq_booking]</code> · White-label ready for client sites.</p>
				</div>
				<span style="background:#cfff63;color:#0b1513;padding:6px 12px;border-radius:9999px;font-size:12px;font-weight:700;">Shortcode: [jcq_booking]</span>
			</div>

			<nav class="jcq-bk-tabs">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=jcq-booking-system' ) ); ?>" class="jcq-bk-tab <?php echo 'bookings' === $tab ? 'is-active' : ''; ?>">Bookings (<?php echo count( $rows ); ?>)</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=jcq-booking-system&tab=settings' ) ); ?>" class="jcq-bk-tab <?php echo 'settings' === $tab ? 'is-active' : ''; ?>">Settings &amp; Schedule</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=jcq-booking-system&tab=notifications' ) ); ?>" class="jcq-bk-tab <?php echo 'notifications' === $tab ? 'is-active' : ''; ?>">Email Notifications</a>
			</nav>

			<?php if ( 'bookings' === $tab ) : ?>
				<div class="jcq-bk-stats">
					<div class="jcq-bk-stat"><span>Pending</span><strong><?php echo (int) $counts['pending']; ?></strong></div>
					<div class="jcq-bk-stat"><span>Confirmed</span><strong><?php echo (int) $counts['confirmed']; ?></strong></div>
					<div class="jcq-bk-stat"><span>Completed</span><strong><?php echo (int) $counts['completed']; ?></strong></div>
				</div>
				<div class="jcq-bk-card">
					<?php if ( empty( $rows ) ) : ?>
						<p style="margin:0;color:#64748b;">No bookings yet. Add <code>[jcq_booking]</code> to any page to start accepting appointments.</p>
					<?php else : ?>
						<table class="jcq-bk-table">
							<thead>
								<tr><th>Ref</th><th>Date &amp; Time</th><th>Service</th><th>Customer</th><th>Status</th><th>Action</th></tr>
							</thead>
							<tbody>
								<?php foreach ( $rows as $r ) : ?>
									<tr>
										<td><code><?php echo esc_html( $r->ref_code ); ?></code></td>
										<td><strong><?php echo esc_html( $r->booking_date ); ?></strong><br><?php echo esc_html( $r->time_slot ); ?></td>
										<td><?php echo esc_html( $r->service ); ?><?php if ( $r->notes ) : ?><br><small style="color:#64748b;"><?php echo esc_html( $r->notes ); ?></small><?php endif; ?></td>
										<td><strong><?php echo esc_html( $r->customer_name ); ?></strong><br><?php echo esc_html( $r->customer_email ); ?><?php if ( $r->customer_phone ) : ?><br><?php echo esc_html( $r->customer_phone ); ?><?php endif; ?></td>
										<td><span class="jcq-st jcq-st--<?php echo esc_attr( $r->status ); ?>"><?php echo esc_html( $r->status ); ?></span></td>
										<td>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:6px;align-items:center;">
												<input type="hidden" name="action" value="jcq_booking_status" />
												<input type="hidden" name="booking_id" value="<?php echo (int) $r->id; ?>" />
												<?php wp_nonce_field( 'jcq_booking_status' ); ?>
												<select name="new_status" style="font-size:12px;">
													<?php foreach ( array( 'pending', 'confirmed', 'completed', 'cancelled' ) as $st ) : ?>
														<option value="<?php echo esc_attr( $st ); ?>" <?php selected( $r->status, $st ); ?>><?php echo esc_html( ucfirst( $st ) ); ?></option>
													<?php endforeach; ?>
												</select>
												<button type="submit" class="button button-small">Update</button>
											</form>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			<?php elseif ( 'settings' === $tab ) : ?>
				<form method="post" action="options.php" class="jcq-bk-card">
					<?php settings_fields( 'jcq_booking_group' ); ?>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[_jcq_tab]" value="settings" />
					<div class="jcq-bk-field"><label>Brand Name</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[brand_name]" value="<?php echo esc_attr( $s['brand_name'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Booking Heading</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[heading]" value="<?php echo esc_attr( $s['heading'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Subheading</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[subheading]" value="<?php echo esc_attr( $s['subheading'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Colors (Primary / Accent / Text on Accent)</label>
						<div style="display:flex;gap:12px;align-items:center;">
							<input type="color" name="<?php echo esc_attr( $opt ); ?>[primary_color]" value="<?php echo esc_attr( $s['primary_color'] ); ?>" />
							<input type="color" name="<?php echo esc_attr( $opt ); ?>[accent_color]" value="<?php echo esc_attr( $s['accent_color'] ); ?>" />
							<input type="color" name="<?php echo esc_attr( $opt ); ?>[accent_ink]" value="<?php echo esc_attr( $s['accent_ink'] ); ?>" />
						</div>
					</div>
					<div class="jcq-bk-field"><label>Available Days</label>
						<div style="display:flex;gap:12px;flex-wrap:wrap;">
							<?php
							$day_names = array( '1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat', '7' => 'Sun' );
							foreach ( $day_names as $num => $lbl ) :
								?>
								<label style="display:inline-flex;align-items:center;gap:4px;font-weight:500;">
									<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[days][]" value="<?php echo esc_attr( $num ); ?>" <?php checked( in_array( $num, $s['days'], true ) ); ?> />
									<?php echo esc_html( $lbl ); ?>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
					<div class="jcq-bk-field"><label>Max Bookings Per Time Slot</label><input type="number" min="1" max="20" name="<?php echo esc_attr( $opt ); ?>[max_per_slot]" value="<?php echo (int) $s['max_per_slot']; ?>" style="max-width:120px;" /></div>
					<div class="jcq-bk-field"><label>Services (one per line: <code>Name | Duration | Price</code>)</label><textarea rows="4" name="<?php echo esc_attr( $opt ); ?>[services]"><?php echo esc_textarea( $s['services'] ); ?></textarea></div>
					<div class="jcq-bk-field"><label>Time Slots (one per line)</label><textarea rows="5" name="<?php echo esc_attr( $opt ); ?>[slots]"><?php echo esc_textarea( $s['slots'] ); ?></textarea></div>
					<?php submit_button( 'Save Booking Settings' ); ?>
				</form>
			<?php else : ?>
				<?php if ( isset( $_GET['test_sent'] ) ) : ?>
					<div class="notice <?php echo '1' === $_GET['test_sent'] ? 'notice-success' : 'notice-error'; ?> is-dismissible" style="margin:0 0 14px;">
						<p><?php echo '1' === $_GET['test_sent'] ? 'Test notification email sent! Check your inbox (and spam folder).' : 'wp_mail() failed to send the test email. Check your server or SMTP plugin configuration.'; ?></p>
					</div>
				<?php endif; ?>
				<form method="post" action="options.php" class="jcq-bk-card">
					<?php settings_fields( 'jcq_booking_group' ); ?>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[_jcq_tab]" value="notifications" />
					<h2 style="margin-top:0;">Email Delivery &amp; Recipients</h2>
					<div class="jcq-bk-field"><label>Primary Admin Notification Email</label><input type="email" name="<?php echo esc_attr( $opt ); ?>[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Additional CC Recipients (comma-separated, optional)</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[notify_cc]" value="<?php echo esc_attr( $s['notify_cc'] ); ?>" placeholder="team@example.com, assistant@example.com" /></div>
					<div class="jcq-bk-field"><label>Sender "From" Name</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[email_from_name]" value="<?php echo esc_attr( $s['email_from_name'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Sender "From" Email Address</label><input type="email" name="<?php echo esc_attr( $opt ); ?>[email_from_address]" value="<?php echo esc_attr( $s['email_from_address'] ); ?>" /></div>

					<hr style="margin:20px 0;border:0;border-top:1px solid #e2e8f0;" />
					<h2>Notification Triggers</h2>
					<div class="jcq-bk-field">
						<label style="font-weight:500;"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[notify_admin_enabled]" value="1" <?php checked( ! empty( $s['notify_admin_enabled'] ) ); ?> /> Send admin alert email on every new booking</label>
						<label style="font-weight:500;"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[notify_customer_enabled]" value="1" <?php checked( ! empty( $s['notify_customer_enabled'] ) ); ?> /> Send instant confirmation email to the customer</label>
						<label style="font-weight:500;"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[notify_status_enabled]" value="1" <?php checked( ! empty( $s['notify_status_enabled'] ) ); ?> /> Email customer when booking status changes to <strong>Confirmed</strong> or <strong>Cancelled</strong></label>
					</div>

					<hr style="margin:20px 0;border:0;border-top:1px solid #e2e8f0;" />
					<h2>Email Templates</h2>
					<p style="font-size:12.5px;color:#475569;">Available placeholders: <code>{brand_name}</code> <code>{ref}</code> <code>{service}</code> <code>{date}</code> <code>{slot}</code> <code>{name}</code> <code>{email}</code> <code>{phone}</code> <code>{notes}</code> <code>{status}</code></p>
					<div class="jcq-bk-field"><label>Admin Notification Subject</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[admin_email_subject]" value="<?php echo esc_attr( $s['admin_email_subject'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Admin Notification Body</label><textarea rows="5" name="<?php echo esc_attr( $opt ); ?>[admin_email_body]"><?php echo esc_textarea( $s['admin_email_body'] ); ?></textarea></div>
					<div class="jcq-bk-field"><label>Customer Confirmation Subject</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[cust_email_subject]" value="<?php echo esc_attr( $s['cust_email_subject'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Customer Confirmation Body</label><textarea rows="5" name="<?php echo esc_attr( $opt ); ?>[cust_email_body]"><?php echo esc_textarea( $s['cust_email_body'] ); ?></textarea></div>
					<div class="jcq-bk-field"><label>Status Update Subject (Confirmed / Cancelled)</label><input type="text" name="<?php echo esc_attr( $opt ); ?>[status_email_subject]" value="<?php echo esc_attr( $s['status_email_subject'] ); ?>" /></div>
					<div class="jcq-bk-field"><label>Status Update Body</label><textarea rows="4" name="<?php echo esc_attr( $opt ); ?>[status_email_body]"><?php echo esc_textarea( $s['status_email_body'] ); ?></textarea></div>
					<?php submit_button( 'Save Notification Settings' ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="jcq-bk-card">
					<input type="hidden" name="action" value="jcq_booking_test_email" />
					<?php wp_nonce_field( 'jcq_booking_test_email' ); ?>
					<h3 style="margin-top:0;">Send Test Email</h3>
					<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
						<input type="email" name="test_to" value="<?php echo esc_attr( $s['notify_email'] ); ?>" style="min-width:260px;padding:6px 10px;" required />
						<button type="submit" class="button button-secondary">Send Test Email</button>
					</div>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function register_routes(): void {
		register_rest_route( 'jcq-booking/v1', '/slots', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'handle_get_slots' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route( 'jcq-booking/v1', '/book', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'handle_create_booking' ),
			'permission_callback' => '__return_true',
		) );
	}

	public static function handle_get_slots( WP_REST_Request $req ) {
		self::ensure_table();
		global $wpdb;
		$s    = self::get_settings();
		$date = sanitize_text_field( $req->get_param( 'date' ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Invalid date.' ), 400 );
		}

		$ts  = strtotime( $date );
		$dow = (string) gmdate( 'N', $ts ); // 1=Mon .. 7=Sun
		if ( ! in_array( $dow, $s['days'], true ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'closed' => true, 'slots' => array() ), 200 );
		}

		$all_slots = array_values( array_filter( array_map( 'trim', explode( "\n", $s['slots'] ) ) ) );
		$table     = self::table_name();
		$booked    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT time_slot, COUNT(*) AS cnt FROM {$table} WHERE booking_date = %s AND status != 'cancelled' GROUP BY time_slot",
				$date
			),
			OBJECT_K
		);

		$max = max( 1, (int) $s['max_per_slot'] );
		$out = array();
		foreach ( $all_slots as $slot ) {
			$cnt   = isset( $booked[ $slot ] ) ? (int) $booked[ $slot ]->cnt : 0;
			$out[] = array(
				'label'     => $slot,
				'available' => $cnt < $max,
				'remaining' => max( 0, $max - $cnt ),
			);
		}
		return new WP_REST_Response( array( 'ok' => true, 'closed' => false, 'slots' => $out ), 200 );
	}

	public static function handle_create_booking( WP_REST_Request $req ) {
		self::ensure_table();
		global $wpdb;
		$ip  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
		$key = 'jcq_bk_rl_' . md5( $ip );
		$cnt = (int) get_transient( $key );
		if ( $cnt >= 10 ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Too many requests. Please wait a minute.' ), 429 );
		}
		set_transient( $key, $cnt + 1, MINUTE_IN_SECONDS );

		$s       = self::get_settings();
		$p       = $req->get_json_params();
		$service = trim( sanitize_text_field( $p['service'] ?? '' ) );
		$date    = trim( sanitize_text_field( $p['date'] ?? '' ) );
		$slot    = trim( sanitize_text_field( $p['slot'] ?? '' ) );
		$name    = trim( sanitize_text_field( $p['name'] ?? '' ) );
		$email   = trim( sanitize_email( $p['email'] ?? '' ) );
		$phone   = trim( sanitize_text_field( $p['phone'] ?? '' ) );
		$notes   = trim( sanitize_textarea_field( $p['notes'] ?? '' ) );

		if ( '' === $service || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || '' === $slot || '' === $name || ! is_email( $email ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Please complete all required booking fields.' ), 400 );
		}

		$table   = self::table_name();
		$current = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE booking_date = %s AND time_slot = %s AND status != 'cancelled'",
				$date,
				$slot
			)
		);
		if ( $current >= max( 1, (int) $s['max_per_slot'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Sorry, that time slot was just booked. Please pick another slot.' ), 409 );
		}

		$ref = 'BK-' . strtoupper( wp_generate_password( 6, false, false ) );
		$wpdb->insert(
			$table,
			array(
				'ref_code'       => $ref,
				'service'        => $service,
				'booking_date'   => $date,
				'time_slot'      => $slot,
				'customer_name'  => $name,
				'customer_email' => $email,
				'customer_phone' => $phone,
				'notes'          => $notes,
				'status'         => 'pending',
				'created_at'     => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		$vars = array(
			'brand_name' => $s['brand_name'],
			'ref'        => $ref,
			'service'    => $service,
			'date'       => $date,
			'slot'       => $slot,
			'name'       => $name,
			'email'      => $email,
			'phone'      => $phone,
			'notes'      => $notes,
			'status'     => 'Pending',
		);

		if ( ! empty( $s['notify_admin_enabled'] ) ) {
			$admin_subject = self::format_email_text( $s['admin_email_subject'], $vars );
			$admin_body    = self::format_email_text( $s['admin_email_body'], $vars );
			wp_mail( $s['notify_email'], $admin_subject, $admin_body, self::build_mail_headers( $s, $name . ' <' . $email . '>', true ) );
		}

		if ( ! empty( $s['notify_customer_enabled'] ) ) {
			$cust_subject = self::format_email_text( $s['cust_email_subject'], $vars );
			$cust_body    = self::format_email_text( $s['cust_email_body'], $vars );
			wp_mail( $email, $cust_subject, $cust_body, self::build_mail_headers( $s, $s['notify_email'] ) );
		}

		return new WP_REST_Response( array(
			'ok'      => true,
			'ref'     => $ref,
			'message' => "Booking {$ref} received for {$date} at {$slot}! Confirmation sent to {$email}.",
		), 200 );
	}

	public static function render_shortcode(): string {
		$s         = self::get_settings();
		$services  = array_values( array_filter( array_map( 'trim', explode( "\n", $s['services'] ) ) ) );
		$slots_url = rest_url( 'jcq-booking/v1/slots' );
		$book_url  = rest_url( 'jcq-booking/v1/book' );
		$today     = wp_date( 'Y-m-d' );
		ob_start();
		?>
		<style>
		.jcq-bk-wrap { max-width: 720px; margin: 0 auto; background: #fff; border: 1px solid rgba(17,45,39,0.14); border-radius: 16px; overflow: hidden; box-shadow: 0 18px 40px rgba(11,21,19,0.08); font-family: inherit; }
		.jcq-bk-banner { padding: 22px 24px; background: <?php echo esc_attr( $s['primary_color'] ); ?>; color: #fff; border-bottom: 4px solid <?php echo esc_attr( $s['accent_color'] ); ?>; }
		.jcq-bk-banner h3 { margin: 0; font-size: 22px; color: #fff; }
		.jcq-bk-banner p { margin: 6px 0 0; font-size: 14px; opacity: 0.85; }
		.jcq-bk-form { padding: 24px; display: flex; flex-direction: column; gap: 16px; }
		.jcq-bk-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
		@media (max-width: 600px) { .jcq-bk-row { grid-template-columns: 1fr; } }
		.jcq-bk-lbl { display: block; font-size: 13px; font-weight: 700; color: #0b1513; margin-bottom: 6px; }
		.jcq-bk-form select, .jcq-bk-form input, .jcq-bk-form textarea { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; box-sizing: border-box; }
		.jcq-bk-slots { display: flex; flex-wrap: wrap; gap: 8px; }
		.jcq-bk-slot { padding: 8px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #f8fafc; color: #0b1513; font-size: 13px; font-weight: 600; cursor: pointer; }
		.jcq-bk-slot.is-selected { background: <?php echo esc_attr( $s['primary_color'] ); ?>; color: #fff; border-color: <?php echo esc_attr( $s['primary_color'] ); ?>; }
		.jcq-bk-slot:disabled { opacity: 0.4; cursor: not-allowed; text-decoration: line-through; }
		.jcq-bk-submit { padding: 12px 18px; border-radius: 9999px; border: 0; background: <?php echo esc_attr( $s['accent_color'] ); ?>; color: <?php echo esc_attr( $s['accent_ink'] ); ?>; font-weight: 700; font-size: 14px; cursor: pointer; }
		.jcq-bk-msg { padding: 12px 14px; border-radius: 10px; font-size: 14px; display: none; }
		.jcq-bk-msg.is-ok { display: block; background: #dcfce7; color: #166534; }
		.jcq-bk-msg.is-err { display: block; background: #fee2e2; color: #991b1b; }
		</style>
		<div class="jcq-bk-wrap" id="jcq-booking-widget">
			<div class="jcq-bk-banner">
				<h3><?php echo esc_html( $s['heading'] ); ?></h3>
				<p><?php echo esc_html( $s['subheading'] ); ?></p>
			</div>
			<form class="jcq-bk-form" id="jcq_booking_form">
				<div class="jcq-bk-row">
					<div>
						<label class="jcq-bk-lbl" for="jcq_bk_service">Select Service *</label>
						<select id="jcq_bk_service" required>
							<?php foreach ( $services as $sv ) : ?>
								<option value="<?php echo esc_attr( $sv ); ?>"><?php echo esc_html( $sv ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div>
						<label class="jcq-bk-lbl" for="jcq_bk_date">Preferred Date *</label>
						<input id="jcq_bk_date" type="date" min="<?php echo esc_attr( $today ); ?>" value="<?php echo esc_attr( $today ); ?>" required />
					</div>
				</div>
				<div>
					<span class="jcq-bk-lbl">Available Time Slots *</span>
					<div class="jcq-bk-slots" id="jcq_bk_slots">Loading slots...</div>
					<input type="hidden" id="jcq_bk_slot" required />
				</div>
				<div class="jcq-bk-row">
					<div>
						<label class="jcq-bk-lbl" for="jcq_bk_name">Your Name *</label>
						<input id="jcq_bk_name" type="text" required placeholder="Full Name" />
					</div>
					<div>
						<label class="jcq-bk-lbl" for="jcq_bk_email">Email Address *</label>
						<input id="jcq_bk_email" type="email" required placeholder="you@company.com" />
					</div>
				</div>
				<div class="jcq-bk-row">
					<div>
						<label class="jcq-bk-lbl" for="jcq_bk_phone">Phone / Viber</label>
						<input id="jcq_bk_phone" type="tel" placeholder="Optional" />
					</div>
					<div>
						<label class="jcq-bk-lbl" for="jcq_bk_notes">Project / Appointment Notes</label>
						<input id="jcq_bk_notes" type="text" placeholder="Optional brief details" />
					</div>
				</div>
				<div id="jcq_bk_status" class="jcq-bk-msg" role="status"></div>
				<button type="submit" class="jcq-bk-submit" id="jcq_bk_submit">Confirm Booking</button>
			</form>
		</div>
		<script>
		(function () {
			function initJcqBooking() {
				const dateEl = document.getElementById('jcq_bk_date');
				const slotsWrap = document.getElementById('jcq_bk_slots');
				const slotInput = document.getElementById('jcq_bk_slot');
				const form = document.getElementById('jcq_booking_form');
				const statusEl = document.getElementById('jcq_bk_status');
				if (!dateEl || !form) return;
				const slotsBase = <?php echo wp_json_encode( $slots_url ); ?>;
				const bookUrl = <?php echo wp_json_encode( $book_url ); ?>;
				async function loadSlots() {
					slotInput.value = '';
					slotsWrap.textContent = 'Checking availability...';
					try {
						const u = new URL(slotsBase, window.location.origin);
						u.searchParams.set('date', dateEl.value);
						const r = await fetch(u.toString());
						const d = await r.json();
						slotsWrap.innerHTML = '';
						if (d.closed || !d.slots || !d.slots.length) {
							slotsWrap.textContent = 'Closed on this day. Please choose another date.';
							return;
						}
						d.slots.forEach((sl) => {
							const b = document.createElement('button');
							b.type = 'button';
							b.className = 'jcq-bk-slot';
							b.textContent = sl.label;
							b.disabled = !sl.available;
							b.addEventListener('click', () => {
								slotsWrap.querySelectorAll('.jcq-bk-slot').forEach(x => x.classList.remove('is-selected'));
								b.classList.add('is-selected');
								slotInput.value = sl.label;
							});
							slotsWrap.appendChild(b);
						});
					} catch (e) {
						slotsWrap.textContent = 'Could not load slots. Please refresh.';
					}
				}
				dateEl.addEventListener('change', loadSlots);
				loadSlots();
				form.addEventListener('submit', async (e) => {
					e.preventDefault();
					statusEl.className = 'jcq-bk-msg';
					if (!slotInput.value) {
						statusEl.textContent = 'Please select an available time slot.';
						statusEl.classList.add('is-err');
						return;
					}
					const btn = document.getElementById('jcq_bk_submit');
					btn.disabled = true;
					try {
						const r = await fetch(bookUrl, {
							method: 'POST',
							headers: { 'Content-Type': 'application/json' },
							body: JSON.stringify({
								service: document.getElementById('jcq_bk_service').value,
								date: dateEl.value,
								slot: slotInput.value,
								name: document.getElementById('jcq_bk_name').value.trim(),
								email: document.getElementById('jcq_bk_email').value.trim(),
								phone: document.getElementById('jcq_bk_phone').value.trim(),
								notes: document.getElementById('jcq_bk_notes').value.trim()
							})
						});
						const d = await r.json();
						statusEl.textContent = d.message || 'Done';
						statusEl.classList.add(d.ok ? 'is-ok' : 'is-err');
						if (d.ok) { form.reset(); dateEl.value = <?php echo wp_json_encode( $today ); ?>; loadSlots(); }
					} catch (err) {
						statusEl.textContent = 'Connection error. Please try again.';
						statusEl.classList.add('is-err');
					} finally {
						btn.disabled = false;
					}
				});
			}
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', initJcqBooking);
			} else {
				initJcqBooking();
			}
		})();
		</script>
		<?php
		return (string) ob_get_clean();
	}
}

JCQ_Booking_System::init();
