<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Namoman_Korean_Speller_Admin {

	const OPTION_KEY   = 'namoman_kp_bareun_api_key';
	const PAGE_SLUG    = 'namoman-korean-speller';
	const NONCE_ACTION = 'namoman_kp_save_settings';
	const NONCE_FIELD  = 'namoman_kp_nonce';

	/** Register WordPress admin menu and user profile hooks. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'render_user_profile_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_user_profile_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_profile_fields' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_profile_fields' ) );
	}

	/** Add Korean Speller page under Settings. */
	public static function add_settings_page() {
		add_options_page(
			__( 'Korean Speller 설정', 'namoman-korean-speller' ),
			__( 'Korean Speller', 'namoman-korean-speller' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/** Render and handle Bareun AI API key settings form. */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$saved = false;
		if ( isset( $_POST['namoman_kp_submit'] ) ) {
			check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );
			$raw_key = isset( $_POST[ self::OPTION_KEY ] ) ? wp_unslash( $_POST[ self::OPTION_KEY ] ) : '';
			update_option( self::OPTION_KEY, sanitize_text_field( $raw_key ) );
			$saved = true;
		}

		$api_key = get_option( self::OPTION_KEY, '' );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Namoman Korean Speller 설정', 'namoman-korean-speller' ); ?></h1>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html__( '설정이 저장되었습니다.', 'namoman-korean-speller' ); ?></p>
				</div>
			<?php endif; ?>
			<form method="post" action="">
				<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="<?php echo esc_attr( self::OPTION_KEY ); ?>">
								<?php echo esc_html__( '바른AI API 키 (폴백용)', 'namoman-korean-speller' ); ?>
							</label>
						</th>
						<td>
							<input
								type="password"
								id="<?php echo esc_attr( self::OPTION_KEY ); ?>"
								name="<?php echo esc_attr( self::OPTION_KEY ); ?>"
								value="<?php echo esc_attr( $api_key ); ?>"
								class="regular-text"
								autocomplete="off"
							/>
							<p class="description">
								<?php echo esc_html__( '네이버 검사기 실패 시 폴백으로 사용할 바른AI(bareun.ai) API 키를 입력하세요. 비워두면 폴백을 건너뜁니다.', 'namoman-korean-speller' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( '저장', 'namoman-korean-speller' ), 'primary', 'namoman_kp_submit' ); ?>
			</form>
		</div>
		<?php
	}

	/** Render per-user Bareun AI API key field on WordPress Profile screen. */
	public static function render_user_profile_fields( $user ) {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$user_key = get_user_meta( $user->ID, self::OPTION_KEY, true );
		?>
		<h2><?php echo esc_html__( 'Korean Speller 개인 API 설정', 'namoman-korean-speller' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th>
					<label for="namoman_kp_user_bareun_api_key">
						<?php echo esc_html__( '개인 바른AI API 키', 'namoman-korean-speller' ); ?>
					</label>
				</th>
				<td>
					<input
						type="password"
						id="namoman_kp_user_bareun_api_key"
						name="namoman_kp_user_bareun_api_key"
						value="<?php echo esc_attr( $user_key ); ?>"
						class="regular-text"
						autocomplete="off"
					/>
					<p class="description">
						<?php echo esc_html__( '개별 바른AI(bareun.ai) API 키를 입력하면 사이트 공용 키보다 우선 사용됩니다. 비워두면 사이트 설정 키를 사용합니다.', 'namoman-korean-speller' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/** Save per-user Bareun AI API key from Profile screen. */
	public static function save_user_profile_fields( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		check_admin_referer( 'update-user_' . $user_id );

		if ( isset( $_POST['namoman_kp_user_bareun_api_key'] ) ) {
			$raw_key = wp_unslash( $_POST['namoman_kp_user_bareun_api_key'] );
			update_user_meta( $user_id, self::OPTION_KEY, sanitize_text_field( $raw_key ) );
		}
	}
}
