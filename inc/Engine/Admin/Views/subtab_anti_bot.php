<?php
defined( 'ABSPATH' ) or die( 'No script kiddies please!' );
use Ultimate_WP_Booster\Engine\Options\Options;
use Ultimate_WP_Booster\Engine\Security\AntiBotProtection;

$deep_page_on  = (int) Options::get( 'uwb_antibot_challenge_deep_page', 1 );
$rate_limit_on = (int) Options::get( 'uwb_antibot_rate_limit_enabled', 1 );
$flood_404_on  = (int) Options::get( 'uwb_antibot_404_enabled', 1 );
$bad_bots_on   = (int) Options::get( 'uwb_antibot_block_bad_bots', 1 );
?>
<!-- SUB-TAB: Anti-Bot & DDoS Shield -->
<div id="subtab-anti_bot" class="uwb-subtab-content">
	<div style="background:#f8fafc; border:1px solid var(--uwb-border); border-radius:12px; padding:24px; margin-bottom:24px;">
		<?php
		$this->render_submodule_header(
			'uwb_antibot_enabled',
			'Anti-Bot & L7 DDoS Shield (SEO-Safe)',
			'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
			0
		);
		?>
		<p style="color:var(--uwb-text-muted); margin-top:0; margin-bottom:20px; font-size:13px; line-height:1.5;">
			Chặn bot cào dữ liệu và tấn công L7 DDoS ngay tại <code>plugins_loaded</code> (trước khi load Theme &amp; WooCommerce DB), đồng thời tự động xác thực DNS 2 chiều (FCrDNS) cho Googlebot, Bingbot, Applebot, YandexBot để không ảnh hưởng SEO.
		</p>

		<?php
		$cookie_ttl_min = (int) Options::get( 'uwb_antibot_cookie_ttl_minutes', 0 );
		if ( $cookie_ttl_min <= 0 ) {
			$cookie_ttl_min = max( 1, (int) Options::get( 'uwb_antibot_cookie_ttl', 1 ) * 60 );
		}
		?>
		<div class="uwb-form-group">
			<label for="uwb_antibot_cookie_ttl_minutes">Verified Human Cookie TTL (Minutes)</label>
			<input type="number" min="1" max="10080" name="uwb_antibot_cookie_ttl_minutes" id="uwb_antibot_cookie_ttl_minutes" value="<?php echo esc_attr( $cookie_ttl_min ); ?>" />
			<p class="description">
				Thời gian lưu cookie đã vượt qua JS Challenge (tính bằng phút, mặc định: <code>60</code> phút).<br>
				<strong>Chọn nhanh:</strong>
				<button type="button" class="button button-small uwb-quick-fill" data-target="#uwb_antibot_cookie_ttl_minutes" data-val="1">1 phút</button>
				<button type="button" class="button button-small uwb-quick-fill" data-target="#uwb_antibot_cookie_ttl_minutes" data-val="10">10 phút</button>
				<button type="button" class="button button-small uwb-quick-fill" data-target="#uwb_antibot_cookie_ttl_minutes" data-val="15">15 phút</button>
				<button type="button" class="button button-small uwb-quick-fill" data-target="#uwb_antibot_cookie_ttl_minutes" data-val="30">30 phút</button>
				<button type="button" class="button button-small uwb-quick-fill" data-target="#uwb_antibot_cookie_ttl_minutes" data-val="60">1 tiếng</button>
				<button type="button" class="button button-small uwb-quick-fill" data-target="#uwb_antibot_cookie_ttl_minutes" data-val="1440">24 tiếng</button>
			</p>
		</div>

		<?php
		$captcha_mode = (string) Options::get( 'uwb_antibot_captcha_mode', 'none' );
		?>
		<div class="uwb-form-group">
			<label for="uwb_antibot_captcha_mode">Verification Method (JS Challenge / Google reCAPTCHA)</label>
			<select name="uwb_antibot_captcha_mode" id="uwb_antibot_captcha_mode" style="width:100%; border:1px solid var(--uwb-border); border-radius:8px; padding:10px 12px;">
				<option value="none" <?php selected( $captcha_mode, 'none' ); ?>>Disabled — Built-in JS Challenge (No API key needed)</option>
				<option value="v2" <?php selected( $captcha_mode, 'v2' ); ?>>Google reCAPTCHA v2 (Checkbox "I'm not a robot")</option>
				<option value="v3" <?php selected( $captcha_mode, 'v3' ); ?>>Google reCAPTCHA v3 (Invisible Score-based)</option>
			</select>
			<p class="description">Chọn phương thức xác minh khi IP bị chặn thử thách. Nếu chưa nhập đủ Site Key &amp; Secret Key, hệ thống tự fallback về JS Challenge mặc định.</p>
		</div>

		<div id="uwb-antibot-recaptcha-keys-group" style="<?php echo in_array( $captcha_mode, array( 'v2', 'v3' ), true ) ? '' : 'display:none;'; ?>">
			<div class="uwb-form-group">
				<label for="uwb_antibot_recaptcha_site_key">Google reCAPTCHA Site Key</label>
				<input type="text" name="uwb_antibot_recaptcha_site_key" id="uwb_antibot_recaptcha_site_key" value="<?php echo esc_attr( Options::get( 'uwb_antibot_recaptcha_site_key', '' ) ); ?>" placeholder="6Lc..." />
			</div>
			<div class="uwb-form-group">
				<label for="uwb_antibot_recaptcha_secret_key">Google reCAPTCHA Secret Key</label>
				<input type="password" name="uwb_antibot_recaptcha_secret_key" id="uwb_antibot_recaptcha_secret_key" value="<?php echo esc_attr( Options::get( 'uwb_antibot_recaptcha_secret_key', '' ) ); ?>" placeholder="6Lc..." autocomplete="new-password" />
			</div>
			<div class="uwb-form-group" id="uwb-antibot-recaptcha-v3-score-group" style="<?php echo $captcha_mode === 'v3' ? '' : 'display:none;'; ?>">
				<label for="uwb_antibot_recaptcha_v3_score">reCAPTCHA v3 Minimum Score (0.1 - 0.9)</label>
				<input type="number" step="0.1" min="0.1" max="0.9" name="uwb_antibot_recaptcha_v3_score" id="uwb_antibot_recaptcha_v3_score" value="<?php echo esc_attr( Options::get( 'uwb_antibot_recaptcha_v3_score', 0.5 ) ); ?>" />
				<p class="description">Điểm tối thiểu để cho qua (mặc định <code>0.5</code>; <code>0.1</code> dễ nhất, <code>0.9</code> gắt nhất).</p>
			</div>
		</div>

		<?php
		$this->render_toggle_switch(
			'uwb_antibot_challenge_search',
			'Challenge Search Queries (?s=)',
			'Yêu cầu JS Challenge với các truy vấn tìm kiếm nội bộ.',
			false,
			1
		);
		$this->render_toggle_switch(
			'uwb_antibot_challenge_filters',
			'Challenge Product/Archive Filters',
			'Bảo vệ bộ lọc WooCommerce / YITH (<code>yith_wcan</code>, <code>filter_</code>, <code>pa_</code>, <code>min_price</code>...).',
			false,
			1
		);
		$this->render_toggle_switch(
			'uwb_antibot_protect_login',
			'Protect wp-login.php (JS Challenge + Block Bot POST)',
			'Yêu cầu JS Challenge khi vào <code>wp-login.php</code> và chặn ngay các request <code>POST</code> brute-force chưa qua xác minh.',
			false,
			1
		);
		$this->render_toggle_switch(
			'uwb_antibot_challenge_deep_page',
			'Challenge Deep Pagination (/page/N+)',
			'Chặn bot cào các trang phân trang sâu gây nghẽn SQL OFFSET.',
			false,
			1
		);
		?>
		<div class="uwb-form-group" id="uwb-antibot-deep-page-threshold-group" style="<?php echo $deep_page_on ? '' : 'display:none;'; ?>">
			<label for="uwb_antibot_deep_page_threshold">Deep Pagination Threshold (Page &ge; N)</label>
			<input type="number" min="2" max="500" name="uwb_antibot_deep_page_threshold" id="uwb_antibot_deep_page_threshold" value="<?php echo esc_attr( Options::get( 'uwb_antibot_deep_page_threshold', 2 ) ); ?>" />
			<p class="description">Mặc định: <code>2</code> (áp dụng cho <code>/page/2/</code> hoặc <code>?paged=2</code> trở lên).</p>
		</div>

		<?php
		$this->render_toggle_switch(
			'uwb_antibot_rate_limit_enabled',
			'L7 Burst Rate Limiter (Per IP)',
			'Kích hoạt JS Challenge nếu 1 IP gửi quá nhiều request PHP trong 10 giây (lưu tại <code>wp-content/cache/uwb-ratelimit/</code>, không ghi <code>wp_options</code>).',
			false,
			1
		);
		?>
		<div class="uwb-form-group" id="uwb-antibot-ratelimit-max-group" style="<?php echo $rate_limit_on ? '' : 'display:none;'; ?>">
			<label for="uwb_antibot_rate_limit_max">Max Requests per 10s (per IP)</label>
			<input type="number" min="5" max="1000" name="uwb_antibot_rate_limit_max" id="uwb_antibot_rate_limit_max" value="<?php echo esc_attr( Options::get( 'uwb_antibot_rate_limit_max', 5 ) ); ?>" />
			<p class="description">Mặc định: <code>5</code> req/10s. Vượt ngưỡng này, IP chưa qua xác minh sẽ nhận JS Challenge (HTTP 429).</p>
		</div>

		<?php
		$this->render_toggle_switch(
			'uwb_antibot_404_enabled',
			'Challenge on Excessive 404s (404 Flood)',
			'Kích hoạt JS Challenge nếu 1 IP truy cập quá nhiều link 404 (bot dò lỗ hổng / spam 404).',
			false,
			1
		);
		?>
		<div class="uwb-form-group" id="uwb-antibot-404-max-group" style="<?php echo $flood_404_on ? '' : 'display:none;'; ?>">
			<label for="uwb_antibot_404_max">Max 404 Requests per 60s (per IP)</label>
			<input type="number" min="3" max="500" name="uwb_antibot_404_max" id="uwb_antibot_404_max" value="<?php echo esc_attr( Options::get( 'uwb_antibot_404_max', 10 ) ); ?>" />
			<p class="description">Mặc định: <code>10</code> lần 404 / 60 giây. Vượt ngưỡng này, IP sẽ bị đẩy sang JS Challenge ở lần đó và các request tiếp theo.</p>
		</div>

		<?php
		$this->render_toggle_switch(
			'uwb_antibot_block_bad_bots',
			'Block Empty UA & Known Scraper Bots (HTTP 403)',
			'Chặn ngay các request rỗng User-Agent hoặc nằm trong danh sách bot cào dữ liệu bên dưới.',
			false,
			1
		);
		?>
		<div class="uwb-form-group" id="uwb-antibot-bad-bots-group" style="<?php echo $bad_bots_on ? '' : 'display:none;'; ?>">
			<label for="uwb_antibot_bad_bots_list">Bad Bots / Scrapers List (one substring per line)</label>
			<textarea name="uwb_antibot_bad_bots_list" id="uwb_antibot_bad_bots_list" rows="5"><?php echo esc_textarea( Options::get( 'uwb_antibot_bad_bots_list', AntiBotProtection::DEFAULT_BAD_BOTS ) ); ?></textarea>
		</div>

		<div class="uwb-form-group">
			<label for="uwb_antibot_whitelist_ips">Whitelisted IPs / CIDRs (one per line)</label>
			<textarea name="uwb_antibot_whitelist_ips" id="uwb_antibot_whitelist_ips" rows="4" placeholder="1.2.3.4&#10;10.0.0.0/24"><?php echo esc_textarea( Options::get( 'uwb_antibot_whitelist_ips', '' ) ); ?></textarea>
		</div>

		<div class="uwb-form-group" style="margin-bottom:0;">
			<label for="uwb_antibot_exclude_paths">Excluded URL Paths (one per line)</label>
			<textarea name="uwb_antibot_exclude_paths" id="uwb_antibot_exclude_paths" rows="4" placeholder="/checkout&#10;/my-account&#10;/webhook"><?php echo esc_textarea( Options::get( 'uwb_antibot_exclude_paths', '' ) ); ?></textarea>
		</div>

		<?php $this->render_module_banner_end(); ?>
	</div>
</div>
