(function($) {
    // Coupon codes are not case-sensitive; show them as the shop writes them.
    $(document).on('input', 'input[name="coupon_code"]', function() {
        this.value = this.value.toUpperCase();
    });
})(jQuery);
