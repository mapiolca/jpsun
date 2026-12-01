(function ($) {
	'use strict';

	$(function () {
		$('.jpsun-deposit-selection').on('change', function () {
			if (this.checked) {
				$(this.form).find('.jpsun-deposit-selection').not(this).prop('checked', false);
			}
		});
		if (!$.fn.tooltip) {
			return;
		}
		$('.jpsun-deposit-status-help, .jpsun-deposit-application').each(function () {
			const container = $(this);
			const url = container.attr('data-tooltip-url') || container.attr('href');
			const trigger = container.is('a') ? container : container.children('a, span').first();
			if (!trigger.length || trigger.tooltip('instance')) {
				return;
			}

			trigger.attr('title', trigger.attr('title') || trigger.text());
			let request;
			trigger.tooltip({
				tooltipClass: 'mytooltip',
				content: function (show) {
					if (!request) {
						request = $.get(url).fail(function () {
							request = null;
						});
					}
					request.done(show);
				}
			});
		});
	});
}(jQuery));
