(function () {
	'use strict';

	if (!window.WPSPG || !window.WPSPG.generateUrl) {
		return;
	}

	function createGenerateButton() {
		var button = document.createElement('a');
		button.className = 'components-button is-secondary wpspg-editor-generate-button';
		button.href = window.WPSPG.generateUrl;
		button.target = '_blank';
		button.rel = 'noopener';
		button.textContent = window.WPSPG.buttonText || 'Generate social graphics';

		return button;
	}

	function injectBlockEditorButton() {
		if (document.querySelector('.wpspg-editor-generate-button')) {
			return true;
		}

		var toolbar = document.querySelector('.edit-post-header__settings, .editor-header__settings');
		if (!toolbar) {
			return false;
		}

		toolbar.insertBefore(createGenerateButton(), toolbar.firstChild);
		return true;
	}

	if (injectBlockEditorButton()) {
		return;
	}

	var attempts = 0;
	var interval = window.setInterval(function () {
		attempts += 1;

		if (injectBlockEditorButton() || attempts > 40) {
			window.clearInterval(interval);
		}
	}, 250);
})();
