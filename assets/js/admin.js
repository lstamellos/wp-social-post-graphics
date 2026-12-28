(function () {
	'use strict';

	var config = window.WPSPG || {};
	var badgeInputClass = 'wpspg-editor-badge-input';

	function t(key, fallback, number) {
		return String(config[key] || fallback).replace('%d', number === undefined ? '' : number);
	}

	var authorState = { show: !!config.showAuthor };

	function limitBadgeText(value) {
		var maxLength = parseInt(config.maxBadgeLength || 120, 10);
		return String(value || '').slice(0, maxLength);
	}

	var layoutState = {
		layout: String(config.layout || ''),
		direction: String(config.splitDirection || '')
	};
	var imageCache = {};

	function loadImage(url, callback) {
		var image;
		if (!url) {
			callback(null);
			return;
		}
		if (imageCache[url]) {
			if (imageCache[url].complete) {
				callback(imageCache[url].ok ? imageCache[url] : null);
			} else {
				imageCache[url].addEventListener('load', function () { callback(imageCache[url]); });
				imageCache[url].addEventListener('error', function () { callback(null); });
			}
			return;
		}
		image = new window.Image();
		imageCache[url] = image;
		image.onload = function () { image.ok = true; callback(image); };
		image.onerror = function () { image.ok = false; callback(null); };
		image.src = url;
	}

	function drawPostPreview(canvas, option, state) {
		var data = config.previewData || {};
		var settings = data.settings || {};
		var token = String(Date.now()) + Math.random();

		canvas.setAttribute('data-token', token);
		loadImage(state.imageUrl, function (image) {
			loadImage(data.logoUrl, function (logo) {
				loadImages(state.showAuthor ? (data.authorAvatars || []) : [], function (avatars) {
				if (canvas.getAttribute('data-token') !== token || !window.WPSPGPreview) {
					return;
				}
				window.WPSPGPreview.render(canvas, {
					width: option.width,
					height: option.height,
					safe: option.safe && option.safe.top !== undefined ? option.safe : { top: 0, right: 0, bottom: 0, left: 0 },
					image: image,
					logo: logo,
					title: state.title || '',
					badge: state.badge || '',
					urlText: data.urlText || '',
					author: state.showAuthor ? (data.authorText || '') : '',
					avatars: avatars,
					layout: state.layout || settings.image_display_mode,
					direction: state.direction || settings.split_direction,
					settings: settings
				});
				});
			});
		});
	}

	function loadImages(urls, callback) {
		var results = [];
		(function next(index) {
			if (index >= urls.length) {
				callback(results);
				return;
			}
			loadImage(urls[index], function (image) {
				results.push(image);
				next(index + 1);
			});
		}(0));
	}

	// Shared with studio.js.
	window.WPSPGEditor = { drawPostPreview: drawPostPreview, effectiveLayout: effectiveLayout, limitBadgeText: limitBadgeText };

	function effectiveLayout(layout) {
		var settings = (config.previewData || {}).settings || {};
		return layout || settings.image_display_mode || '';
	}

	function urlWithBadgeOptions(url, badgeText, dimensions) {
		var parsedUrl;

		if (!url) {
			return '';
		}

		try {
			parsedUrl = new URL(url, window.location.origin);
			parsedUrl.searchParams.set('category_badge_text', limitBadgeText(badgeText));
			parsedUrl.searchParams.delete('wpspg_dimensions[]');
			parsedUrl.searchParams.set('wpspg_dimensions_submitted', '1');
			parsedUrl.searchParams.set('wpspg_show_author', authorState.show ? '1' : '0');
			parsedUrl.searchParams.set('wpspg_layout_submitted', '1');
			parsedUrl.searchParams.set('wpspg_layout', layoutState.layout);
			parsedUrl.searchParams.set('wpspg_split_direction', layoutState.direction);
			(dimensions || getSelectedDimensions()).forEach(function (dimension) {
				parsedUrl.searchParams.append('wpspg_dimensions[]', dimension);
			});
			return parsedUrl.toString();
		} catch (error) {
			return url;
		}
	}

	function getSelectedDimensions() {
		var checked = Array.prototype.slice.call(document.querySelectorAll('.wpspg-dimension-input:checked, input[name="wpspg_dimensions[]"]:checked'));
		return checked.map(function (input) { return input.value; });
	}


	function updateGenerateButtonUrls(value) {
		var badgeText = limitBadgeText(value);
		var dimensions = getSelectedDimensions();
		var buttons = document.querySelectorAll('.wpspg-generate-button, .wpspg-editor-generate-button');

		buttons.forEach(function (button) {
			var baseUrl = button.getAttribute('data-wpspg-base-url') || button.href;
			button.setAttribute('data-wpspg-base-url', baseUrl);
			button.href = urlWithBadgeOptions(baseUrl, badgeText, dimensions);
			button.removeAttribute('aria-disabled');
			button.classList.remove('disabled');
		});
	}

	function bindExistingBadgeField() {
		var input = document.querySelector('#wpspg_category_badge_text');
		if (!input) {
			return;
		}

		var maxLength = parseInt(config.maxBadgeLength || 120, 10);
		var counter = document.createElement('span');
		counter.className = 'wpspg-badge-counter';
		counter.setAttribute('aria-hidden', 'true');
		input.parentNode.insertBefore(counter, input.nextSibling);

		function updateCounter() {
			counter.textContent = input.value.length + ' / ' + maxLength;
		}

		updateGenerateButtonUrls(input.value);
		updateCounter();
		input.addEventListener('input', function () {
			input.value = limitBadgeText(input.value);
			updateGenerateButtonUrls(input.value);
			updateCounter();
		});

		document.querySelectorAll('.wpspg-badge-source-checkbox').forEach(function (checkbox) {
			checkbox.addEventListener('change', function () {
				var values = Array.prototype.slice.call(document.querySelectorAll('.wpspg-badge-source-checkbox:checked')).map(function (checked) { return checked.value; }).filter(Boolean);
				input.value = limitBadgeText(values.join(' · '));
				updateGenerateButtonUrls(input.value);
				updateCounter();
			});
		});

		document.querySelectorAll('input[name="wpspg_dimensions[]"]').forEach(function (checkbox) {
			checkbox.addEventListener('change', function () { updateGenerateButtonUrls(input.value); });
		});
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

	function createButtonElement(text, url, className) {
		var button = document.createElement('a');
		button.className = className;
		button.href = url;
		button.target = '_blank';
		button.rel = 'noopener';
		button.textContent = text;

		return button;
	}

	function sanitizeCarouselSlides(slides) {
		return (slides || []).map(function (slide) {
			return { text: String((slide && slide.text) || '').slice(0, 1200), badge: limitBadgeText((slide && slide.badge) || ''), image_id: parseInt((slide && slide.image_id) || 0, 10) || 0 };
		}).slice(0, 10);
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

	function initClassicLayoutControls() {
		var layoutField = document.querySelector('#wpspg_layout');
		var directionField = document.querySelector('#wpspg_split_direction_post');
		var badgeField = document.querySelector('#wpspg_category_badge_text');
		var titleField = document.querySelector('#title');
		var authorField = document.querySelector('#wpspg_show_author');
		var open = {};

		if (!layoutField || !directionField) {
			return;
		}

		function currentState() {
			var data = config.previewData || {};
			return {
				layout: layoutField.value,
				direction: directionField.value,
				showAuthor: !!(authorField && authorField.checked),
				badge: (badgeField && badgeField.value) || data.badge || '',
				title: (titleField && titleField.value) || data.title || '',
				imageUrl: data.imageUrl || ''
			};
		}

		function refresh() {
			layoutState.layout = layoutField.value;
			layoutState.direction = directionField.value;
			authorState.show = !!(authorField && authorField.checked);
			directionField.closest('.wpspg-split-direction-field').style.display = effectiveLayout(layoutField.value) === 'split_panel' ? '' : 'none';
			Object.keys(open).forEach(function (key) {
				if (open[key]) {
					drawPostPreview(open[key].canvas, open[key].option, currentState());
				}
			});
			updateGenerateButtonUrls(badgeField ? badgeField.value : '');
		}

		layoutField.addEventListener('change', refresh);
		directionField.addEventListener('change', refresh);
		if (authorField) {
			authorField.addEventListener('change', refresh);
		}
		if (badgeField) {
			badgeField.addEventListener('input', refresh);
		}
		if (titleField) {
			titleField.addEventListener('input', refresh);
		}

		document.querySelectorAll('.wpspg-dimension-options input[name="wpspg_dimensions[]"]').forEach(function (checkbox) {
			var option = (config.dimensionOptions || []).filter(function (item) { return item.key === checkbox.value; })[0];
			var link;
			var box;

			if (!option) {
				return;
			}

			link = document.createElement('a');
			link.href = '#';
			link.className = 'wpspg-dimension-preview-toggle';
			link.textContent = config.previewText || 'Preview';
			box = document.createElement('div');
			box.className = 'wpspg-dimension-preview';
			box.style.display = 'none';
			checkbox.parentNode.appendChild(document.createTextNode(' '));
			checkbox.parentNode.appendChild(link);
			checkbox.parentNode.parentNode.insertBefore(box, checkbox.parentNode.nextSibling);

			link.addEventListener('click', function (event) {
				var canvas;
				event.preventDefault();
				if (open[option.key]) {
					open[option.key] = null;
					box.style.display = 'none';
					box.innerHTML = '';
					link.textContent = config.previewText || 'Preview';
					return;
				}
				canvas = document.createElement('canvas');
				canvas.className = 'wpspg-dimension-preview-canvas';
				box.appendChild(canvas);
				box.style.display = '';
				open[option.key] = { canvas: canvas, option: option };
				link.textContent = config.closePreviewText || 'Close preview';
				drawPostPreview(canvas, option, currentState());
			});
		});

		refresh();
	}

	function initEditorControls() {
		bindExistingBadgeField();
		initClassicLayoutControls();

		// The block editor has its own studio (studio.js); only the classic editor needs a fallback button.
		if (!config.generateUrl || config.isBlockEditor) {
			return;
		}

		if (injectClassicEditorControls()) {
			return;
		}

		var attempts = 0;
		var interval = window.setInterval(function () {
			attempts += 1;

			if (injectClassicEditorControls() || attempts > 40) {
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

	function initLivePreview() {
		var canvas = document.querySelector('.wpspg-live-preview');
		var dimensionSelect = document.querySelector('.wpspg-preview-dimension');
		var settingsWrap = document.querySelector('.wpspg-settings-wrap');
		var ctx;
		var logoImage = new window.Image();
		var logoReady = false;

		if (!canvas || !dimensionSelect || !settingsWrap || !canvas.getContext) {
			return;
		}

		ctx = canvas.getContext('2d');

		function getFieldValue(key, fallback) {
			var field = settingsWrap.querySelector('[name="wpspg_settings[' + key + ']"]');
			if (!field) {
				return fallback;
			}
			if (field.type === 'checkbox') {
				return field.checked;
			}
			return field.value || fallback;
		}

		function getNumber(key, fallback) {
			var value = parseInt(getFieldValue(key, fallback), 10);
			return Number.isFinite(value) ? value : fallback;
		}

		function normalizeHex(value, fallback) {
			value = String(value || '').trim();
			if (/^#[0-9a-f]{3}([0-9a-f]{3})?$/i.test(value)) {
				return value;
			}
			return fallback;
		}

		function hexToRgb(hex) {
			hex = normalizeHex(hex, '#000000').replace('#', '');
			if (hex.length === 3) {
				hex = hex.split('').map(function (char) { return char + char; }).join('');
			}
			return {
				red: parseInt(hex.slice(0, 2), 16),
				green: parseInt(hex.slice(2, 4), 16),
				blue: parseInt(hex.slice(4, 6), 16)
			};
		}

		function rgba(hex, opacityPercent) {
			var rgb = hexToRgb(hex);
			return 'rgba(' + rgb.red + ',' + rgb.green + ',' + rgb.blue + ',' + (Math.max(0, Math.min(100, opacityPercent)) / 100) + ')';
		}

		function drawRoundedRect(x, y, width, height, radius) {
			radius = Math.max(0, Math.min(radius, width / 2, height / 2));
			ctx.beginPath();
			ctx.moveTo(x + radius, y);
			ctx.lineTo(x + width - radius, y);
			ctx.quadraticCurveTo(x + width, y, x + width, y + radius);
			ctx.lineTo(x + width, y + height - radius);
			ctx.quadraticCurveTo(x + width, y + height, x + width - radius, y + height);
			ctx.lineTo(x + radius, y + height);
			ctx.quadraticCurveTo(x, y + height, x, y + height - radius);
			ctx.lineTo(x, y + radius);
			ctx.quadraticCurveTo(x, y, x + radius, y);
			ctx.closePath();
		}

		function wrapCanvasText(text, maxWidth) {
			var words = String(text || '').split(/\s+/).filter(Boolean);
			var lines = [];
			var line = '';
			words.forEach(function (word) {
				var candidate = line ? line + ' ' + word : word;
				if (!line || ctx.measureText(candidate).width <= maxWidth) {
					line = candidate;
				} else {
					lines.push(line);
					line = word;
				}
			});
			if (line) {
				lines.push(line);
			}
			return lines;
		}

		function getLogoUrl() {
			var image = document.querySelector('.wpspg-logo-preview-image');
			return image ? image.currentSrc || image.src || '' : '';
		}

		function refreshLogo() {
			var logoUrl = getLogoUrl();
			logoReady = false;
			if (!logoUrl) {
				drawPreview();
				return;
			}
			logoImage = new window.Image();
			logoImage.onload = function () {
				logoReady = true;
				drawPreview();
			};
			logoImage.onerror = function () {
				logoReady = false;
				drawPreview();
			};
			logoImage.src = logoUrl;
		}

		function createSampleImage() {
			var sample = window.document.createElement('canvas');
			var sctx;
			var sky;
			sample.width = 900;
			sample.height = 600;
			sctx = sample.getContext('2d');
			sky = sctx.createLinearGradient(0, 0, 0, 600);
			sky.addColorStop(0, '#5aa9e6');
			sky.addColorStop(0.7, '#ffd9a0');
			sctx.fillStyle = sky;
			sctx.fillRect(0, 0, 900, 600);
			sctx.fillStyle = '#fff6d6';
			sctx.beginPath();
			sctx.arc(700, 160, 55, 0, Math.PI * 2);
			sctx.fill();
			sctx.fillStyle = '#4b6a88';
			sctx.beginPath();
			sctx.moveTo(0, 450);
			sctx.lineTo(180, 250);
			sctx.lineTo(320, 390);
			sctx.lineTo(480, 190);
			sctx.lineTo(680, 420);
			sctx.lineTo(780, 330);
			sctx.lineTo(900, 450);
			sctx.lineTo(900, 600);
			sctx.lineTo(0, 600);
			sctx.fill();
			sctx.fillStyle = '#1f4e5f';
			sctx.fillRect(0, 500, 900, 100);
			return sample;
		}

		var sampleImage = createSampleImage();
		var settingKeys = ['border_padding', 'border_thickness', 'border_radius', 'border_line_type', 'text_color', 'accent_color', 'card_accent_color', 'card_opacity', 'panel_color', 'overlay_color', 'overlay_opacity', 'gradient_direction', 'badge_background_color', 'badge_background_opacity', 'badge_background_radius', 'badge_font_size', 'url_font_size', 'title_font_size', 'title_vertical_alignment', 'split_direction', 'image_display_mode'];

		function drawPreview() {
			var selected = dimensionSelect.options[dimensionSelect.selectedIndex];
			var settings = {};
			settingKeys.forEach(function (key) {
				settings[key] = getFieldValue(key, '');
			});
			settings.typographic_texture = !!getFieldValue('typographic_texture', false);
			settings.typographic_thumbnail = !!getFieldValue('typographic_thumbnail', false);

			window.WPSPGPreview.render(canvas, {
				width: parseInt(selected.getAttribute('data-width') || '1200', 10),
				height: parseInt(selected.getAttribute('data-height') || '630', 10),
				safe: {
					top: parseInt(selected.getAttribute('data-safe-top') || '0', 10),
					right: parseInt(selected.getAttribute('data-safe-right') || '0', 10),
					bottom: parseInt(selected.getAttribute('data-safe-bottom') || '0', 10),
					left: parseInt(selected.getAttribute('data-safe-left') || '0', 10)
				},
				image: sampleImage,
				logo: logoReady ? logoImage : null,
				title: t('previewTitle', 'Sample post title for social graphics'),
				badge: 'CATEGORY · JULY 9, 2026',
				urlText: String(getFieldValue('custom_site_url_text', '') || 'example.com'),
				settings: settings
			});
		}

		settingsWrap.querySelectorAll('input, select').forEach(function (field) {
			field.addEventListener('input', drawPreview);
			field.addEventListener('change', function () {
				if (field.id === 'wpspg_logo_attachment_id') {
					window.setTimeout(refreshLogo, 100);
				} else {
					drawPreview();
				}
			});
		});
		dimensionSelect.addEventListener('change', drawPreview);
		refreshLogo();
		drawPreview();
	}


	function initSettingsTabs() {
		var wrap = document.querySelector('.wpspg-settings-main');
		var layoutSelect = document.querySelector('#wpspg_image_display_mode');
		var nav;
		var groups = {};
		var order = [];
		var labels = (config.tabLabels || {});
		var current = 'general';
		var rows;

		if (!wrap) {
			return;
		}

		// Group general cards and design rows by their tab.
		wrap.querySelectorAll('.wpspg-settings-card[data-wpspg-tab]').forEach(function (card) {
			(groups.general = groups.general || []).push(card);
		});
		wrap.querySelectorAll('.wpspg-design-settings-table > tbody > tr, .wpspg-design-settings-table > tr').forEach(function (row) {
			if (row.classList.contains('wpspg-settings-section-row')) {
				current = row.getAttribute('data-wpspg-tab') || 'layout';
			}
			row.setAttribute('data-wpspg-row-tab', current === 'general' ? 'layout' : current);
			(groups[row.getAttribute('data-wpspg-row-tab')] = groups[row.getAttribute('data-wpspg-row-tab')] || []).push(row);
		});

		order = ['general', 'layout', 'colors', 'badges', 'typography', 'frame'].filter(function (key) { return groups[key]; });
		nav = document.createElement('h2');
		nav.className = 'nav-tab-wrapper wpspg-tabs';
		order.forEach(function (key) {
			var link = document.createElement('a');
			link.href = '#wpspg-' + key;
			link.className = 'nav-tab';
			link.setAttribute('data-wpspg-tab-link', key);
			link.textContent = labels[key] || key;
			nav.appendChild(link);
		});
		wrap.insertBefore(nav, wrap.firstChild);

		function showTab(key) {
			var designCard = wrap.querySelector('.wpspg-design-card');
			order.forEach(function (name) {
				groups[name].forEach(function (node) {
					node.style.display = name === key ? '' : 'none';
				});
			});
			if (designCard) {
				designCard.style.display = key === 'general' ? 'none' : '';
			}
			nav.querySelectorAll('.nav-tab').forEach(function (link) {
				link.classList.toggle('nav-tab-active', link.getAttribute('data-wpspg-tab-link') === key);
			});
			applyLayoutVisibility();
			try { window.sessionStorage.setItem('wpspgTab', key); } catch (error) { /* ignore */ }
		}

		function applyLayoutVisibility() {
			var layout = layoutSelect ? layoutSelect.value : '';
			wrap.querySelectorAll('.wpspg-layout-option').forEach(function (row) {
				var allowed = (row.getAttribute('data-wpspg-layouts') || '').split(' ');
				var tabKey = row.getAttribute('data-wpspg-row-tab');
				var tabVisible = row.parentNode && nav.querySelector('.nav-tab-active') && nav.querySelector('.nav-tab-active').getAttribute('data-wpspg-tab-link') === tabKey;
				row.style.display = tabVisible && allowed.indexOf(layout) !== -1 ? '' : 'none';
			});
		}

		nav.addEventListener('click', function (event) {
			var link = event.target.closest('[data-wpspg-tab-link]');
			if (link) {
				event.preventDefault();
				showTab(link.getAttribute('data-wpspg-tab-link'));
			}
		});
		if (layoutSelect) {
			layoutSelect.addEventListener('change', applyLayoutVisibility);
		}

		var start = 'general';
		try { start = window.sessionStorage.getItem('wpspgTab') || 'general'; } catch (error) { /* ignore */ }
		showTab(order.indexOf(start) !== -1 ? start : 'general');
	}

	function initColorPickers() {
		var $ = window.jQuery;

		if (!$ || !$.fn || !$.fn.wpColorPicker) {
			return;
		}

		$('input[data-wpspg-color-picker]').each(function () {
			var $field = $(this);

			$field.wpColorPicker({
				change: function (event, ui) {
					$field.val(ui.color.toString());
					event.target.dispatchEvent(new window.Event('input', { bubbles: true }));
				},
				clear: function () {
					$field.val('');
					$field[0].dispatchEvent(new window.Event('input', { bubbles: true }));
				}
			});
		});
	}

	function initAdminControls() {
		initColorPickers();
		initLogoSelector();
		initSettingsTabs();
		initLivePreview();
		initEditorControls();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAdminControls);
	} else {
		initAdminControls();
	}
}());
