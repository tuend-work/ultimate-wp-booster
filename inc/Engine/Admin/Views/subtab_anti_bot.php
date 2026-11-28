<?php
defined( 'ABSPATH' ) or die( 'No script kiddies please!' );
use Ultimate_WP_Booster\Engine\Options\Options;
use Ultimate_WP_Booster\Engine\Security\AntiBotProtection;
?>
<!-- SUB-TAB: Anti-Bot & DDoS Shield -->
<div id="subtab-anti_bot" class="uwb-subtab-content">
	<div class="uwb-card">
		<div class="uwb-card-header">
			<h3>Anti-Bot &amp; L7 DDoS Shield (SEO-Safe)</h3>
		</div>
		<div class="uwb-card-body">
			<p style="color:var(--uwb-text-muted); margin-top:0; margin-bottom:20px;">
				Chặn bot cào dữ liệu và tấn công L7 DDoS ngay tại <code>plugins_loaded</code> (trước khi load Theme &amp; WooCommerce DB), đồng thời tự động xác thực DNS 2 chiều (FCrDNS) cho Googlebot, Bingbot, Applebot, YandexBot để không ảnh hưởng SEO.
			</p>

			<?php
			$this->render_toggle_switch(
				'uwb_antibot_enabled',
				'Enable Anti-Bot & DDoS Shield',
				'Bật lá chắn JS Challenge + Rate Limit + Bad Bot Blocker ngay trước khi WordPress tải giao diện và truy vấn nặng.'
			);
			?>

			<div class="uwb-grid-2" style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">
				<div>
					<?php
					$this->render_toggle_switch(
						'uwb_antibot_challenge_search',
						'Challenge Search Queries (?s=)',
						'Yêu cầu JS Challenge với các truy vấn tìm kiếm nội bộ.'
					);
					$this->render_toggle_switch(
						'uwb_antibot_challenge_filters',
						'Challenge Product/Archive Filters',
						'Bảo vệ bộ lọc WooCommerce / YITH (<code>yith_wcan</code>, <code>filter_</code>, <code>pa_</code>, <code>min_price</code>...).'
					);
					$this->render_toggle_switch(
						'uwb_antibot_protect_login',
						'Protect wp-login.php (JS Challenge + Block Bot POST)',
						'Yêu cầu JS Challenge khi vào <code>wp-login.php</code> và chặn ngay các request <code>POST</code> brute-force chưa qua xác minh.'
					);
					?>
				</div>
				<div>
					<?php
					$this->render_toggle_switch(
						'uwb_antibot_challenge_deep_page',
						'Challenge Deep Pagination (/page/N+)',
						'Chặn bot cào các trang phân trang sâu gây nghẽn SQL OFFSET.'
					);
					?>
					<div class="uwb-form-group" style="background:#fff; border:1px solid var(--uwb-border); border-radius:8px; padding:16px; margin-bottom:16px;">
						<label for="uwb_antibot_deep_page_threshold">Deep Pagination Threshold (Page &ge; N)</label>
						<input type="number" min="2" max="500" name="uwb_antibot_deep_page_threshold" id="uwb_antibot_deep_page_threshold" value="<?php echo esc_attr( Options::get( 'uwb_antibot_deep_page_threshold', 10 ) ); ?>" />
						<p class="description">Mặc định: <code>10</code> (áp dụng cho <code>/page/10/</code> hoặc <code>?paged=10</code> trở lên).</p>
					</div>
				</div>
			</div>

			<div class="uwb-grid-2" style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">
				<div>
					<?php
					$this->render_toggle_switch(
						'uwb_antibot_rate_limit_enabled',
						'L7 Burst Rate Limiter (Per IP)',
						'Kích hoạt JS Challenge nếu 1 IP gửi quá nhiều request trong 10 giây.'
					);
					?>
				</div>
				<div class="uwb-form-group" style="background:#fff; border:1px solid var(--uwb-border); border-radius:8px; padding:16px; margin-bottom:16px;">
					<label for="uwb_antibot_rate_limit_max">Max Requests per 10s (per IP)</label>
					<input type="number" min="5" max="1000" name="uwb_antibot_rate_limit_max" id="uwb_antibot_rate_limit_max" value="<?php echo esc_attr( Options::get( 'uwb_antibot_rate_limit_max', 30 ) ); ?>" />
					<p class="description">Vượt ngưỡng này (mặc định <code>30</code> req/10s), IP chưa qua xác minh sẽ nhận JS Challenge (HTTP 429).</p>
				</div>
			</div>

			<div class="uwb-grid-2" style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">
				<div>
					<?php
					$this->render_toggle_switch(
						'uwb_antibot_404_enabled',
						'Challenge on Excessive 404s (404 Flood)',
						'Kích hoạt JS Challenge nếu 1 IP truy cập quá nhiều link 404 (bot dò lỗ hổng / spam 404).'
					);
					?>
				</div>
				<div class="uwb-form-group" style="background:#fff; border:1px solid var(--uwb-border); border-radius:8px; padding:16px; margin-bottom:16px;">
					<label for="uwb_antibot_404_max">Max 404 Requests per 60s (per IP)</label>
					<input type="number" min="3" max="500" name="uwb_antibot_404_max" id="uwb_antibot_404_max" value="<?php echo esc_attr( Options::get( 'uwb_antibot_404_max', 10 ) ); ?>" />
					<p class="description">Vượt ngưỡng này (mặc định <code>10</code> lần 404 / 60 giây), IP sẽ bị đẩy sang JS Challenge ở lần đó và các request tiếp theo.</p>
				</div>
			</div>

			<?php
			$this->render_toggle_switch(
				'uwb_antibot_block_bad_bots',
				'Block Empty UA & Known Scraper Bots (HTTP 403)',
				'Chặn ngay các request rỗng User-Agent hoặc nằm trong danh sách bot cào dữ liệu bên dưới.'
			);
			?>

			<div class="uwb-form-group">
				<label for="uwb_antibot_bad_bots_list">Bad Bots / Scrapers List (one substring per line)</label>
				<textarea name="uwb_antibot_bad_bots_list" id="uwb_antibot_bad_bots_list" rows="5"><?php echo esc_textarea( Options::get( 'uwb_antibot_bad_bots_list', AntiBotProtection::DEFAULT_BAD_BOTS ) ); ?></textarea>
			</div>

			<div class="uwb-grid-2" style="display:grid; grid-template-columns:1fr 1fr; gap:16px;">
				<div class="uwb-form-group">
					<label for="uwb_antibot_whitelist_ips">Whitelisted IPs / CIDRs (one per line)</label>
					<textarea name="uwb_antibot_whitelist_ips" id="uwb_antibot_whitelist_ips" rows="4" placeholder="1.2.3.4&#10;10.0.0.0/24"><?php echo esc_textarea( Options::get( 'uwb_antibot_whitelist_ips', '' ) ); ?></textarea>
				</div>
				<div class="uwb-form-group">
					<label for="uwb_antibot_exclude_paths">Excluded URL Paths (one per line)</label>
					<textarea name="uwb_antibot_exclude_paths" id="uwb_antibot_exclude_paths" rows="4" placeholder="/checkout&#10;/my-account&#10;/webhook"><?php echo esc_textarea( Options::get( 'uwb_antibot_exclude_paths', '' ) ); ?></textarea>
				</div>
			</div>

			<div class="uwb-form-group" style="max-width:300px;">
				<label for="uwb_antibot_cookie_ttl">Verified Human Cookie TTL (Hours)</label>
				<input type="number" min="1" max="168" name="uwb_antibot_cookie_ttl" id="uwb_antibot_cookie_ttl" value="<?php echo esc_attr( Options::get( 'uwb_antibot_cookie_ttl', 12 ) ); ?>" />
				<p class="description">Thời gian lưu cookie đã vượt qua JS Challenge (mặc định: <code>12</code> giờ).</p>
			</div>
		</div>
	</div>
</div>
