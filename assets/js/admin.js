(function () {
	'use strict';

	var config = window.WPSPG || {};
	var badgeInputClass = 'wpspg-editor-badge-input';
	var showDateInputClass = 'wpspg-editor-show-date-input';

	function limitBadgeText(value) {
		var maxLength = parseInt(config.maxBadgeLength || 120, 10);
		return String(value || '').slice(0, maxLength);
	}

	function urlWithBadgeOptions(url, badgeText, showDate) {
		var parsedUrl;

		if (!url) {
			return '';
		}

		try {
			parsedUrl = new URL(url, window.location.origin);
			parsedUrl.searchParams.set('category_badge_text', limitBadgeText(badgeText));
			parsedUrl.searchParams.set('show_post_date', showDate ? '1' : '0');
			return parsedUrl.toString();
		} catch (error) {
			return url;
		}
	}

	function isShowDateChecked() {
		var input = document.querySelector('#wpspg_show_post_date, .' + showDateInputClass);
		return input ? !!input.checked : !!config.showDate;
	}

	function updateGenerateButtonUrls(value) {
		var badgeText = limitBadgeText(value);
		var showDate = isShowDateChecked();
		var buttons = document.querySelectorAll('.wpspg-generate-button, .wpspg-editor-generate-button');

		buttons.forEach(function (button) {
			var baseUrl = button.getAttribute('data-wpspg-base-url') || button.href;
			button.setAttribute('data-wpspg-base-url', baseUrl);
			button.href = urlWithBadgeOptions(baseUrl, badgeText, showDate);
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

		var showDate = document.querySelector('#wpspg_show_post_date');
		if (showDate) {
			showDate.addEventListener('change', function () {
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


	function syncShowDateMeta(value) {
		if (!window.wp || !window.wp.data || !config.showDateMetaKey) {
			return;
		}

		var editor = window.wp.data.dispatch('core/editor');
		if (!editor || !editor.editPost) {
			return;
		}

		editor.editPost({
			meta: (function () {
				var meta = {};
				meta[config.showDateMetaKey] = !!value;
				return meta;
			}())
		});
	}

	function createButtonElement(text, url, className) {
		var button = document.createElement('a');
		button.className = className;
		button.href = url;
		button.target = '_blank';
		button.rel = 'noopener';
		button.textContent = text;

		return button;
	}

	function registerBlockEditorSidebarPanel() {
		var el;
		var useState;
		var PluginDocumentSettingPanel;
		var TextControl;
		var CheckboxControl;
		var Button;
		var registered = false;

		if (!config.generateUrl || !window.wp || !window.wp.plugins || !window.wp.plugins.registerPlugin || !window.wp.element || !window.wp.editPost || !window.wp.editPost.PluginDocumentSettingPanel || !window.wp.components) {
			return false;
		}

		if (document.querySelector('.wpspg-editor-sidebar-panel')) {
			return true;
		}

		el = window.wp.element.createElement;
		useState = window.wp.element.useState;
		PluginDocumentSettingPanel = window.wp.editPost.PluginDocumentSettingPanel;
		TextControl = window.wp.components.TextControl;
		CheckboxControl = window.wp.components.CheckboxControl;
		Button = window.wp.components.Button;

		function SocialPostGraphicsPanel() {
			var badgeState = useState(limitBadgeText(config.badgeText || ''));
			var badgeText = badgeState[0];
			var setBadgeText = badgeState[1];
			var showDateState = useState(!!config.showDate);
			var showDate = showDateState[0];
			var setShowDate = showDateState[1];
			var generateUrl = urlWithBadgeOptions(config.generateUrl, badgeText, showDate);

			function onBadgeChange(value) {
				value = limitBadgeText(value);
				setBadgeText(value);
				syncBadgeMeta(value);
			}

			function onShowDateChange(value) {
				setShowDate(!!value);
				syncShowDateMeta(!!value);
			}

			return el(
				PluginDocumentSettingPanel,
				{
					className: 'wpspg-editor-sidebar-panel',
					name: 'wpspg-social-post-graphics',
					title: config.panelTitle || 'Social Post Graphics'
				},
				el(TextControl, {
					label: config.badgeTextLabel || 'Badge text',
					maxLength: parseInt(config.maxBadgeLength || 120, 10),
					onChange: onBadgeChange,
					value: badgeText
				}),
				config.dateDisplayEnabled ? el(CheckboxControl, {
					checked: showDate,
					className: showDateInputClass,
					label: config.showDateLabel || 'Show post date',
					onChange: onShowDateChange
				}) : null,
				el('div', { className: 'wpspg-editor-sidebar-actions' },
					el(Button, {
						className: 'wpspg-editor-generate-button',
						href: generateUrl,
						isSecondary: true,
						target: '_blank'
					}, config.buttonText || 'Generate social graphics'),
					config.hasGenerated && config.viewUrl ? el(Button, {
						className: 'wpspg-editor-view-button',
						href: config.viewUrl,
						isSecondary: true,
						target: '_blank'
					}, config.viewButtonText || 'View social post graphics') : null
				)
			);
		}

		try {
			window.wp.plugins.registerPlugin('wpspg-social-post-graphics', {
				render: SocialPostGraphicsPanel
			});
			registered = true;
		} catch (error) {
			registered = true;
		}

		return registered;
	}

	function injectClassicEditorControls() {
		var container;

		if (!config.generateUrl || document.querySelector('.wpspg-editor-classic-actions') || document.querySelector('#wpspg-generated-graphics')) {
			return true;
		}

		container = document.querySelector('#side-sortables, #submitdiv .inside');
		if (!container) {
			return false;
		}

		var wrapper = document.createElement('div');
		wrapper.className = 'wpspg-editor-classic-actions postbox';
		wrapper.appendChild(createButtonElement(config.buttonText || 'Generate social graphics', config.generateUrl, 'button button-primary wpspg-editor-generate-button'));
		if (config.hasGenerated && config.viewUrl) {
			wrapper.appendChild(createButtonElement(config.viewButtonText || 'View social post graphics', config.viewUrl, 'button wpspg-editor-view-button'));
		}
		container.insertBefore(wrapper, container.firstChild);
		return true;
	}

	function initEditorControls() {
		bindExistingBadgeField();

		if (!config.generateUrl) {
			return;
		}

		if (registerBlockEditorSidebarPanel() || injectClassicEditorControls()) {
			return;
		}

		var attempts = 0;
		var interval = window.setInterval(function () {
			attempts += 1;

			if (registerBlockEditorSidebarPanel() || injectClassicEditorControls() || attempts > 40) {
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
