<?php

/**
 * Plugin Name: WooCommerce Pre-Order Plugin
 * Tested up to: 7.1.4
 * Description: Pre-Ordering products using specific promo codes and auto-applying promos after purchase.
 * Plugin URI:  https://github.com/Open-WP-Club/WC-Pre-order
 * Version:     0.1.1
 * Author:      Gabriel Kanev
 * Author URI:  https://gkanev.com
 * License:     GPL-2.0 License
 * Text Domain: wc-preorder-plugin
 * Requires Plugins: woocommerce
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * WC requires at least: 7.1
 * WC tested up to:     11.2.2
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace WCPreOrder;

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

define('WC_PREORDER_VERSION', '0.1.1');
define('WC_PREORDER_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WC_PREORDER_PLUGIN_URL', plugin_dir_url(__FILE__));

// Declare HPOS compatibility
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

class WC_PreOrder
{
    private $logger;

    private function logger()
    {
        if (!$this->logger) {
            $this->logger = wc_get_logger();
        }
        return $this->logger;
    }

    public function __construct()
    {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('woocommerce_check_cart_items', array($this, 'validate_cart'));
        add_action('woocommerce_before_checkout_form', array($this, 'validate_cart'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('woocommerce_order_status_completed', array($this, 'check_and_apply_auto_promo'), 10, 1);
        add_action('woocommerce_before_cart', array($this, 'apply_saved_promo_to_cart'), 10);
        add_action('woocommerce_before_checkout_form', array($this, 'apply_saved_promo_to_cart'), 10);
    }

    public function add_admin_menu()
    {
        add_submenu_page(
            'woocommerce',
            __('Pre-Order', 'wc-preorder-plugin'),
            __('Pre-Order', 'wc-preorder-plugin'),
            'manage_woocommerce',
            'wc-preorder',
            array($this, 'settings_page')
        );
    }

    public function settings_page()
    {
        ?>
        <div class="wrap">
            <h2><?php esc_html_e('Pre-Order Settings', 'wc-preorder-plugin'); ?></h2>
            <form method="post" action="options.php">
                <?php
                settings_fields('wc_preorder_settings_group');
                do_settings_sections('wc-preorder');
                submit_button();
                ?>
            </form>
        </div>
        <?php
    }

    public function register_settings()
    {
        register_setting(
            'wc_preorder_settings_group',
            'wc_preorder_settings',
            array($this, 'sanitize_settings')
        );

        add_settings_section(
            'wc_preorder_main_section',
            __('Main Settings', 'wc-preorder-plugin'),
            array($this, 'section_text'),
            'wc-preorder'
        );

        $this->add_settings_field('product_ids', __('Product IDs of Pre-Order items (comma separated)', 'wc-preorder-plugin'));
        $this->add_settings_field('promo_codes', __('Promo Codes (comma separated)', 'wc-preorder-plugin'));
        
        // New section for Auto-apply Promo Codes
        add_settings_section(
            'wc_preorder_auto_apply_section',
            __('Auto-apply Promo Codes Settings', 'wc-preorder-plugin'),
            array($this, 'auto_apply_section_text'),
            'wc-preorder'
        );
        
        $this->add_settings_field('auto_apply_promos', __('Auto-apply Promo Codes', 'wc-preorder-plugin'), 'wc_preorder_auto_apply_section');
        $this->add_settings_field('auto_apply_product_id', __('Waitlist Pre-Order item - Product ID for Auto-apply', 'wc-preorder-plugin'), 'wc_preorder_auto_apply_section');
        $this->add_settings_field('auto_apply_limit', __('Auto-apply Usage Limit', 'wc-preorder-plugin'), 'wc_preorder_auto_apply_section');
        register_setting(
            'wc_preorder_settings_group',
            'wc_preorder_keep_data',
            array(
                'type'              => 'string',
                'default'           => 'no',
                'sanitize_callback' => static fn( $value ) => 'yes' === $value ? 'yes' : 'no',
            )
        );
        add_settings_field(
            'wc_preorder_keep_data',
            __( 'Uninstall', 'wc-preorder-plugin' ),
            static function () {
                printf(
                    '<label><input type="checkbox" name="wc_preorder_keep_data" value="yes" %1$s /> %2$s</label><p class="description">%3$s</p>',
                    checked( 'yes', get_option( 'wc_preorder_keep_data' ), false ),
                    esc_html__( 'Keep data when the plugin is deleted', 'wc-preorder-plugin' ),
                    esc_html__( 'When unticked, deleting the plugin from the Plugins screen also removes its settings and data.', 'wc-preorder-plugin' )
                );
            },
            'wc-preorder',
            'wc_preorder_main_section'
        );
    }

    private function add_settings_field($id, $title, $section = 'wc_preorder_main_section')
    {
        add_settings_field(
            'wc_preorder_' . $id,
            $title,
            array($this, $id . '_field'),
            'wc-preorder',
            $section
        );
    }

    public function sanitize_settings($input)
    {
        $sanitized_input = array();
        
        $sanitized_input['product_ids'] = isset($input['product_ids']) ? sanitize_text_field($input['product_ids']) : '';
        
        // Sanitize promo codes
        $promo_codes = isset($input['promo_codes']) ? sanitize_text_field($input['promo_codes']) : '';
        
        // Sanitize auto-apply promo codes
        $auto_apply_promos = isset($input['auto_apply_promos']) ? sanitize_textarea_field($input['auto_apply_promos']) : '';
        
        // Convert auto-apply promos to an array and remove empty lines
        $auto_apply_promos_array = array_filter(explode("\n", $auto_apply_promos));
        
        // Combine existing promo codes with auto-apply promo codes
        $all_promo_codes = array_merge(
            array_map('trim', explode(',', $promo_codes)),
            array_map('trim', $auto_apply_promos_array)
        );
        
        // Remove duplicates and empty values
        $all_promo_codes = array_unique(array_filter($all_promo_codes));
        
        // Convert back to comma-separated string
        $sanitized_input['promo_codes'] = implode(',', $all_promo_codes);
        
        // Keep the original auto-apply promos
        $sanitized_input['auto_apply_promos'] = $auto_apply_promos;
        
        $sanitized_input['auto_apply_product_id'] = isset($input['auto_apply_product_id']) ? intval($input['auto_apply_product_id']) : '';
        $sanitized_input['auto_apply_limit'] = isset($input['auto_apply_limit']) ? intval($input['auto_apply_limit']) : '';

        return $sanitized_input;
    }

    public function section_text()
    {
        echo '<p>' . esc_html__('Enter your settings below:', 'wc-preorder-plugin') . '</p>';
    }

    public function auto_apply_section_text()
    {
        echo '<p>' . esc_html__('When you buy a product from "Auto-Apply Promo Codes" item you automatically get a promocode. That promocode is used so you can get the Pre-Order item.', 'wc-preorder-plugin') . '</p>';
    }

    public function product_ids_field()
    {
        $this->render_text_field('product_ids');
    }

    public function promo_codes_field()
    {
        $this->render_text_field('promo_codes');
        echo '<p class="description">' . esc_html__('Enter multiple promo codes separated by commas. Auto-apply promo codes are automatically added to this list.', 'wc-preorder-plugin') . '</p>';
    }

    public function auto_apply_promos_field()
    {
        $this->render_textarea_field('auto_apply_promos');
        echo '<p class="description">' . esc_html__('Enter the promo codes to be auto-applied, one per line. These codes will be automatically added to the general Promo Codes list above.', 'wc-preorder-plugin') . '</p>';
    }

    public function auto_apply_product_id_field()
    {
        $this->render_text_field('auto_apply_product_id');
        echo '<p class="description">' . esc_html__('Enter the product ID of the Waitlist Pre-Order item that triggers the auto-apply promo.', 'wc-preorder-plugin') . '</p>';
    }

    public function auto_apply_limit_field()
    {
        $this->render_number_field('auto_apply_limit');
        echo '<p class="description">' . esc_html__('Enter the maximum number of times a user can use the auto-apply promo. Leave blank or 0 for unlimited use.', 'wc-preorder-plugin') . '</p>';
    }

    private function render_text_field($id)
    {
        $options = get_option('wc_preorder_settings');
        $value = isset($options[$id]) ? $options[$id] : '';
        echo "<input type='text' id='wc_preorder_" . esc_attr($id) . "' name='wc_preorder_settings[" . esc_attr($id) . "]' value='" . esc_attr($value) . "' />";
    }

    private function render_textarea_field($id)
    {
        $options = get_option('wc_preorder_settings');
        $value = isset($options[$id]) ? $options[$id] : '';
        echo "<textarea id='wc_preorder_" . esc_attr($id) . "' name='wc_preorder_settings[" . esc_attr($id) . "]' rows='3' cols='50'>" . esc_textarea($value) . "</textarea>";
    }

    private function render_number_field($id)
    {
        $options = get_option('wc_preorder_settings');
        $value = isset($options[$id]) ? $options[$id] : '';
        echo "<input type='number' id='wc_preorder_" . esc_attr($id) . "' name='wc_preorder_settings[" . esc_attr($id) . "]' value='" . esc_attr($value) . "' min='0' />";
    }

    public function validate_cart()
    {
        $options = $this->get_plugin_options();
        $required_promo_codes = array_map('trim', explode(',', $options['promo_codes'] ?? ''));
        $required_product_ids = array_map('intval', explode(',', $options['product_ids'] ?? ''));

        $found_required_product = $this->cart_has_required_product($required_product_ids);

        if ($found_required_product) {
            $valid_promo_code_applied = $this->check_valid_promo_code($required_promo_codes);

            if (!$valid_promo_code_applied) {
                // Other notices stay: they may be errors that must also stop the checkout.
                $message = __('To continue with pre-order products, please apply one of the required promo codes.', 'wc-preorder-plugin');
                if (!wc_has_notice($message, 'error')) {
                    wc_add_notice($message, 'error');
                }
                remove_action('woocommerce_proceed_to_checkout', 'woocommerce_button_proceed_to_checkout', 20);
            }
        }
    }

    private function cart_has_required_product($required_product_ids)
    {
        if (!WC()->cart) {
            return false;
        }
        foreach (WC()->cart->get_cart() as $cart_item) {
            if (in_array($cart_item['product_id'], $required_product_ids)) {
                return true;
            }
        }
        return false;
    }

    private function check_valid_promo_code($required_promo_codes)
    {
        $applied_coupons = WC()->cart->get_applied_coupons();
        foreach ($required_promo_codes as $promo_code) {
            if ($promo_code !== '' && in_array(wc_format_coupon_code($promo_code), array_map('wc_format_coupon_code', $applied_coupons), true)) {
                return true;
            }
        }
        return false;
    }

    public function enqueue_scripts()
    {
        if (!function_exists('is_cart') || !(is_cart() || is_checkout())) {
            return;
        }
        wp_enqueue_script('wc-preorder-script', WC_PREORDER_PLUGIN_URL . 'wc-preorder-script.js', array('jquery'), WC_PREORDER_VERSION, true);
    }

    public function check_and_apply_auto_promo($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            $this->logger()->error("Order not found", array('source' => 'wc-preorder'));
            return;
        }

        // An order completed again (e.g. after a refund is reverted) must not count twice.
        if ($order->get_meta('_wc_preorder_auto_promo_checked')) {
            return;
        }
        $order->update_meta_data('_wc_preorder_auto_promo_checked', 1);
        $order->save_meta_data();

        $options = $this->get_plugin_options();
        $auto_apply_promos = isset($options['auto_apply_promos']) ? array_filter(array_map('trim', explode("\n", $options['auto_apply_promos']))) : array();
        $auto_apply_product_id = isset($options['auto_apply_product_id']) ? intval($options['auto_apply_product_id']) : 0;
        $auto_apply_limit = isset($options['auto_apply_limit']) ? intval($options['auto_apply_limit']) : 0;

        if (empty($auto_apply_promos) || empty($auto_apply_product_id)) {
            return;
        }

        $product_in_order = false;

        // Check if the specified product is in the order
        foreach ($order->get_items() as $item) {
            if ($item->get_product_id() == $auto_apply_product_id) {
                $product_in_order = true;
                break;
            }
        }

        $this->logger()->info("Product in order: " . ($product_in_order ? "Yes" : "No"), array('source' => 'wc-preorder'));

        if ($product_in_order) {
            $user_id = $order->get_user_id();
            if ($user_id) {
                $usage_count = get_user_meta($user_id, 'wc_preorder_auto_apply_usage', true);
                $usage_count = $usage_count ? intval($usage_count) : 0;

                if ($auto_apply_limit > 0 && $usage_count >= $auto_apply_limit) {
                    $this->logger()->info("User has reached the auto-apply usage limit", array('source' => 'wc-preorder'));
                    return;
                }

                // Store only the first available promo code as user meta for later use
                foreach ($auto_apply_promos as $promo_code) {
                    if ($this->coupon_is_usable($promo_code)) {
                        update_user_meta($user_id, 'wc_preorder_next_purchase_promo', $promo_code);
                        update_user_meta($user_id, 'wc_preorder_auto_apply_usage', $usage_count + 1);
                        $this->logger()->info("Auto-apply promo code saved for user " . $user_id . ": " . $promo_code, array('source' => 'wc-preorder'));
                        break; // Exit the loop after finding the first valid promo code
                    }
                }
            } else {
                $this->logger()->info("Order {$order_id} was placed by a guest; no promo code saved", array('source' => 'wc-preorder'));
            }
        }
    }

    /**
     * Whether a coupon exists, has not expired and has uses left.
     *
     * WC_Coupon::is_valid() checks the coupon against the current cart, and
     * there is no cart when an order is completed from the admin.
     */
    private function coupon_is_usable($code)
    {
        $coupon = new \WC_Coupon($code);
        if (!$coupon->get_id()) {
            return false;
        }
        $expires = $coupon->get_date_expires();
        if ($expires && $expires->getTimestamp() < time()) {
            return false;
        }
        $limit = $coupon->get_usage_limit();
        return !$limit || $coupon->get_usage_count() < $limit;
    }

    public function apply_saved_promo_to_cart()
    {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return;
        }

        $next_promo = get_user_meta($user_id, 'wc_preorder_next_purchase_promo', true);

        if (empty($next_promo)) {
            return;
        }

        if (!WC()->cart) {
            return;
        }
        $applied_coupons = WC()->cart->get_applied_coupons();

        // Check if the next promo is already applied
        if (in_array(wc_format_coupon_code($next_promo), $applied_coupons, true)) {
            $this->logger()->info("Auto-apply promo code already applied: " . $next_promo, array('source' => 'wc-preorder'));
            return;
        }

        $result = WC()->cart->apply_coupon($next_promo);

        if ($result) {
            $this->logger()->info("Successfully applied auto-apply promo code: " . $next_promo, array('source' => 'wc-preorder'));
            /* translators: %s: coupon code */
            wc_add_notice(esc_html(sprintf(__('Promo code %s has been automatically applied to your cart.', 'wc-preorder-plugin'), $next_promo)), 'success');

            // Delete the user meta since the promo code has been applied
            delete_user_meta($user_id, 'wc_preorder_next_purchase_promo');
        } else {
            $this->logger()->error("Failed to apply auto-apply promo code: " . $next_promo, array('source' => 'wc-preorder'));
        }
    }

    private function get_plugin_options()
    {
        return get_option('wc_preorder_settings', array());
    }
}

// Instantiate the class
new WC_PreOrder();