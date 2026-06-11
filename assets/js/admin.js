(function () {
	'use strict';

	var config = window.WPSPG || {};
	var badgeInputClass = 'wpspg-editor-badge-input';
	var hideDateInputClass = 'wpspg-editor-hide-date-input';

	function limitBadgeText(value) {
		var maxLength = parseInt(config.maxBadgeLength || 120, 10);
		return String(value || '').slice(0, maxLength);
	}

	function urlWithBadgeOptions(url, badgeText, hideDate) {
		var parsedUrl;

		if (!url) {
			return '';
		}

		try {
			parsedUrl = new URL(url, window.location.origin);
			parsedUrl.searchParams.set('category_badge_text', limitBadgeText(badgeText));
			parsedUrl.searchParams.set('hide_post_date', hideDate ? '1' : '0');
			return parsedUrl.toString();
		} catch (error) {
			return url;
		}
	}

	function isHideDateChecked() {
		var input = document.querySelector('#wpspg_hide_post_date, .' + hideDateInputClass);
		return input ? !!input.checked : !!config.hideDate;
	}

	function updateGenerateButtonUrls(value) {
		var badgeText = limitBadgeText(value);
		var hideDate = isHideDateChecked();
		var buttons = document.querySelectorAll('.wpspg-generate-button, .wpspg-editor-generate-button');

		buttons.forEach(function (button) {
			var baseUrl = button.getAttribute('data-wpspg-base-url') || button.href;
			button.setAttribute('data-wpspg-base-url', baseUrl);
			button.href = urlWithBadgeOptions(baseUrl, badgeText, hideDate);
		});
	}

	function bindExistingBadgeField() {
		var input = document.querySelector('#wpspg_category_badge_text');
		if (!input) {
			return;
		}

		updateGenerateButtonUrls(input.value);
		input.addEventListener('input', function () {
			input.value = limitBadgeText(input.value);
			updateGenerateButtonUrls(input.value);
		});

		var hideDate = document.querySelector('#wpspg_hide_post_date');
		if (hideDate) {
			hideDate.addEventListener('change', function () {
				updateGenerateButtonUrls(input.value);
			});
		}
	}

	function syncBadgeMeta(value) {
		if (!window.wp || !window.wp.data || !config.badgeMetaKey) {
			return;
		}

		var editor = window.wp.data.dispatch('core/editor');
		if (!editor || !editor.editPost) {
			return;
		}

		editor.editPost({
			meta: (function () {
				var meta = {};
				meta[config.badgeMetaKey] = limitBadgeText(value);
				return meta;
			}())
		});
	}


	function syncHideDateMeta(value) {
		if (!window.wp || !window.wp.data || !config.hideDateMetaKey) {
			return;
		}

		var editor = window.wp.data.dispatch('core/editor');
		if (!editor || !editor.editPost) {
			return;
		}

		editor.editPost({
			meta: (function () {
				var meta = {};
				meta[config.hideDateMetaKey] = !!value;
				return meta;
			}())
		});
	}

	function createGenerateButton() {
		var button = document.createElement('a');
		button.className = 'components-button is-secondary wpspg-editor-generate-button';
		button.href = config.generateUrl;
		button.setAttribute('data-wpspg-base-url', config.generateUrl);
		button.target = '_blank';
		button.rel = 'noopener';
		button.textContent = config.buttonText || 'Generate social graphics';

		return button;
	}

	function createBadgeControls() {
		var wrapper = document.createElement('span');
		var label = document.createElement('label');
		var input = document.createElement('input');
		var labelText = document.createElement('span');
		var hideDateLabel = document.createElement('label');
		var hideDateInput = document.createElement('input');

		wrapper.className = 'wpspg-editor-badge-controls';
		label.className = 'wpspg-editor-badge-field';
		labelText.className = 'screen-reader-text';
		labelText.textContent = config.badgeTextLabel || 'Badge text';
		input.type = 'text';
		input.className = badgeInputClass;
		input.maxLength = parseInt(config.maxBadgeLength || 120, 10);
		input.placeholder = config.badgeTextLabel || 'Badge text';
		input.value = limitBadgeText(config.badgeText || '');
		input.addEventListener('input', function () {
			input.value = limitBadgeText(input.value);
			updateGenerateButtonUrls(input.value);
			syncBadgeMeta(input.value);
		});

		hideDateLabel.className = 'wpspg-editor-hide-date-field';
		hideDateInput.type = 'checkbox';
		hideDateInput.className = hideDateInputClass;
		hideDateInput.checked = !!config.hideDate;
		hideDateInput.addEventListener('change', function () {
			updateGenerateButtonUrls(input.value);
			syncHideDateMeta(hideDateInput.checked);
		});

		label.appendChild(labelText);
		label.appendChild(input);
		hideDateLabel.appendChild(hideDateInput);
		hideDateLabel.appendChild(document.createTextNode(config.hideDateLabel || 'Hide post date'));
		wrapper.appendChild(label);
		wrapper.appendChild(hideDateLabel);
		updateGenerateButtonUrls(input.value);

		return wrapper;
	}

	function injectBlockEditorControls() {
		if (!config.generateUrl || document.querySelector('.wpspg-editor-generate-button')) {
			return true;
		}

		var toolbar = document.querySelector('.edit-post-header__settings, .editor-header__settings');
		if (!toolbar) {
			return false;
		}

		toolbar.insertBefore(createGenerateButton(), toolbar.firstChild);
		toolbar.insertBefore(createBadgeControls(), toolbar.firstChild);
		return true;
	}

	function initEditorControls() {
		bindExistingBadgeField();

		if (!config.generateUrl) {
			return;
		}

		if (injectBlockEditorControls()) {
			return;
		}

		var attempts = 0;
		var interval = window.setInterval(function () {
			attempts += 1;

			if (injectBlockEditorControls() || attempts > 40) {
				window.clearInterval(interval);
			}
		}, 250);
	}

	function initLogoSelector() {
		var selectButton = document.querySelector('.wpspg-select-logo');
		var removeButton = document.querySelector('.wpspg-remove-logo');
		var logoInput = document.querySelector('#wpspg_logo_attachment_id');
		var preview = document.querySelector('.wpspg-logo-preview');
		var status = document.querySelector('.wpspg-logo-status');
		var frame;

		if (!selectButton || !logoInput || !preview) {
			return;
		}

		function updateInputValue(value) {
			logoInput.value = value || '';
			logoInput.dispatchEvent(new window.Event('change', {
				bubbles: true
			}));
		}

		function updateStatus(message, isError) {
			if (!status) {
				return;
			}

			status.textContent = message || '';
			status.classList.toggle('wpspg-logo-status-error', !!isError);
		}

		function saveLogoSetting(value, successMessage) {
			var formData;
			var requestUrl = config.ajaxUrl || window.ajaxurl;

			if (!requestUrl || !config.logoSaveNonce || !window.fetch) {
				return;
			}

			updateStatus(config.logoSavingText || 'Saving logo…', false);

			formData = new window.FormData();
			formData.append('action', 'wpspg_save_logo');
			formData.append('nonce', config.logoSaveNonce);
			formData.append('logo_attachment_id', value || '');

			window.fetch(requestUrl, {
				body: formData,
				credentials: 'same-origin',
				method: 'POST'
			}).then(function (response) {
				return response.json();
			}).then(function (response) {
				if (!response || !response.success) {
					updateStatus(
						(response && response.data && response.data.message) || config.logoSaveErrorText || 'Logo could not be saved.',
						true
					);
					return;
				}

				updateInputValue(response.data && response.data.logoAttachmentId ? response.data.logoAttachmentId : '');
				updateStatus((response.data && response.data.message) || successMessage || config.logoSavedText || 'Logo saved.', false);
			}).catch(function () {
				updateStatus(config.logoSaveErrorText || 'Logo could not be saved.', true);
			});
		}

		function replacePreviewContent(element) {
			while (preview.firstChild) {
				preview.removeChild(preview.firstChild);
			}

			preview.appendChild(element);
		}

		function renderPlaceholder() {
			var placeholder = document.createElement('span');
			placeholder.textContent = preview.getAttribute('data-placeholder') || 'No logo selected.';
			replacePreviewContent(placeholder);
		}

		function renderPreview(imageUrl) {
			var image;

			if (!imageUrl) {
				renderPlaceholder();
				return;
			}

			image = document.createElement('img');
			image.className = 'wpspg-logo-preview-image';
			image.src = imageUrl;
			image.alt = '';
			replacePreviewContent(image);
		}

		function getPreviewUrl(attachment) {
			var sizes;

			if (!attachment) {
				return '';
			}

			sizes = attachment.sizes || {};

			if (sizes.medium && sizes.medium.url) {
				return sizes.medium.url;
			}

			if (sizes.thumbnail && sizes.thumbnail.url) {
				return sizes.thumbnail.url;
			}

			if (sizes.full && sizes.full.url) {
				return sizes.full.url;
			}

			return attachment.url || '';
		}

		function getSelectedAttachment() {
			var selection = frame.state().get('selection');

			if (!selection) {
				return null;
			}

			return selection.first() || null;
		}

		function getLogoFrame() {
			if (frame) {
				return frame;
			}

			frame = window.wp.media({
				button: {
					text: config.useLogoText || 'Use this logo'
				},
				library: {
					type: 'image'
				},
				multiple: false,
				title: config.chooseLogoText || 'Choose or upload logo'
			});

			frame.on('open', function () {
				var currentLogoId = parseInt(logoInput.value || '0', 10);
				var selection = frame.state().get('selection');
				var attachment;

				if (!selection) {
					return;
				}

				selection.reset([]);

				if (!currentLogoId) {
					return;
				}

				attachment = window.wp.media.attachment(currentLogoId);
				attachment.fetch().done(function () {
					selection.add(attachment);
				});
			});

			frame.on('select', function () {
				var attachment = getSelectedAttachment();
				var attachmentData;

				if (!attachment) {
					return;
				}

				attachmentData = attachment.toJSON();
				updateInputValue(attachmentData.id);
				renderPreview(getPreviewUrl(attachmentData));
				saveLogoSetting(attachmentData.id, config.logoSavedText);
				if (removeButton) {
					removeButton.disabled = false;
				}
			});

			return frame;
		}

		selectButton.addEventListener('click', function (event) {
			event.preventDefault();
			event.stopPropagation();

			if (!window.wp || !window.wp.media || typeof window.wp.media !== 'function') {
				if (window.console && window.console.error) {
					window.console.error('WP Social Post Graphics: WordPress media gallery scripts are unavailable.');
				}
				return;
			}

			getLogoFrame().open();
		});

		if (removeButton) {
			removeButton.addEventListener('click', function (event) {
				event.preventDefault();
				updateInputValue('');
				renderPlaceholder();
				saveLogoSetting('', config.logoRemovedText);
				removeButton.disabled = true;
			});
		}
	}

	function initAdminControls() {
		initLogoSelector();
		initEditorControls();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAdminControls);
	} else {
		initAdminControls();
	}
}());
