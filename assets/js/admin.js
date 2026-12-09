(function () {
	'use strict';

	var config = window.WPSPG || {};
	var badgeInputClass = 'wpspg-editor-badge-input';

	function t(key, fallback, number) {
		return String(config[key] || fallback).replace('%d', number === undefined ? '' : number);
	}

	function limitBadgeText(value) {
		var maxLength = parseInt(config.maxBadgeLength || 120, 10);
		return String(value || '').slice(0, maxLength);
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

	function registerBlockEditorSidebarPanel() {
		var el;
		var useState;
		var PluginDocumentSettingPanel;
		var TextControl;
		var CheckboxControl;
		var Button;
		var TextareaControl;
		var slideMediaFrame;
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
		TextareaControl = window.wp.components.TextareaControl;

		function SocialPostGraphicsPanel() {
			var badgeState = useState(limitBadgeText(config.badgeText || ''));
			var badgeText = badgeState[0];
			var setBadgeText = badgeState[1];
			var dimensionState = useState(config.dimensions || []);
			var dimensions = dimensionState[0];
			var setDimensions = dimensionState[1];
			var sourceState = useState({});
			var sources = sourceState[0];
			var setSources = sourceState[1];
			var carouselState = useState(sanitizeCarouselSlides(config.carouselSlides || []));
			var carouselSlides = carouselState[0];
			var setCarouselSlides = carouselState[1];
			var generateUrl = urlWithBadgeOptions(config.generateUrl, badgeText, dimensions);

			function onBadgeChange(value) {
				value = limitBadgeText(value);
				setBadgeText(value);
				syncBadgeMeta(value);
			}

			function syncDimensions(nextDimensions) {
				setDimensions(nextDimensions);
				if (window.wp && window.wp.data && config.dimensionsMetaKey) {
					var meta = {};
					meta[config.dimensionsMetaKey] = nextDimensions;
					window.wp.data.dispatch('core/editor').editPost({ meta: meta });
				}
			}

			function syncCarouselSlides(nextSlides) {
				var sanitizedSlides = sanitizeCarouselSlides(nextSlides);
				setCarouselSlides(nextSlides);
				if (window.wp && window.wp.data && config.carouselMetaKey) {
					var meta = {};
					meta[config.carouselMetaKey] = sanitizedSlides;
					window.wp.data.dispatch('core/editor').editPost({ meta: meta });
				}
			}

			function updateCarouselSlide(index, key, value) {
				var next = carouselSlides.map(function (slide) { return Object.assign({}, slide); });
				next[index][key] = value;
				syncCarouselSlides(next);
			}

			function getCarouselSlideImage(slide) {
				var selectedId = parseInt((slide && slide.image_id) || 0, 10) || 0;
				var selectedImage;

				if (!selectedId) {
					return null;
				}

				if (slide && slide.image_url) {
					return { id: selectedId, label: slide.image_label || t('imageNumberText', 'Image #%d', selectedId), url: slide.image_url };
				}

				selectedImage = (config.postImages || []).filter(function (image) { return parseInt(image.id || 0, 10) === selectedId; })[0];
				return selectedImage || { id: selectedId, label: t('imageNumberText', 'Image #%d', selectedId), url: '' };
			}

			function getAttachmentPreviewUrl(attachment) {
				var sizes = (attachment && attachment.sizes) || {};

				if (sizes.medium && sizes.medium.url) {
					return sizes.medium.url;
				}

				if (sizes.thumbnail && sizes.thumbnail.url) {
					return sizes.thumbnail.url;
				}

				return (attachment && (attachment.url || (sizes.full && sizes.full.url))) || '';
			}

			function chooseCarouselSlideImage(index) {
				if (!window.wp || !window.wp.media || typeof window.wp.media !== 'function') {
					return;
				}

				slideMediaFrame = window.wp.media({
					button: { text: config.useSlideImageText || 'Use this background image' },
					library: { type: 'image' },
					multiple: false,
					title: config.chooseSlideImageText || 'Choose or upload background image'
				});

				slideMediaFrame.on('select', function () {
					var attachment = slideMediaFrame.state().get('selection').first();
					var attachmentData = attachment ? attachment.toJSON() : null;
					var next = carouselSlides.map(function (slide) { return Object.assign({}, slide); });

					if (!attachmentData) {
						return;
					}

					next[index].image_id = parseInt(attachmentData.id || 0, 10) || 0;
					next[index].image_url = getAttachmentPreviewUrl(attachmentData);
					next[index].image_label = attachmentData.title || attachmentData.filename || t('imageNumberText', 'Image #%d', next[index].image_id);
					syncCarouselSlides(next);
				});

				slideMediaFrame.open();
			}

			function addCarouselSlide() {
				syncCarouselSlides(carouselSlides.concat([{ text: '', badge: '', image_id: 0 }]));
			}

			function removeCarouselSlideImage(index) {
				var next = carouselSlides.map(function (slide) { return Object.assign({}, slide); });
				next[index].image_id = 0;
				delete next[index].image_url;
				delete next[index].image_label;
				syncCarouselSlides(next);
			}

			function toggleSource(sourceKey, checked) {
				var nextSources = Object.assign({}, sources);
				nextSources[sourceKey] = !!checked;
				setSources(nextSources);
				onBadgeChange(Object.keys(nextSources).filter(function (key) { return nextSources[key] && config.badgeSources[key] && config.badgeSources[key].value; }).map(function (key) { return config.badgeSources[key].value; }).join(' · '));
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
					help: t('badgeHelp', 'Optional. Leave blank to use the post category.'),
					maxLength: parseInt(config.maxBadgeLength || 120, 10),
					onChange: onBadgeChange,
					value: badgeText
				}),
				el('div', { className: 'wpspg-editor-badge-sources' }, Object.keys(config.badgeSources || {}).map(function (sourceKey) {
					var source = config.badgeSources[sourceKey];
					return el(CheckboxControl, {
						checked: !!sources[sourceKey],
						disabled: !source.value,
						key: sourceKey,
						label: source.label,
						onChange: function (checked) { toggleSource(sourceKey, checked); }
					});
				})),
				el('div', { className: 'wpspg-editor-dimensions' }, el('p', {}, t('dimensionsLabel', 'Graphics to generate')), (config.dimensionOptions || []).map(function (option) {
					return el(CheckboxControl, {
						checked: dimensions.indexOf(option.key) !== -1,
						key: option.key,
						label: option.label,
						onChange: function (checked) {
							var next = checked ? dimensions.concat([option.key]) : dimensions.filter(function (key) { return key !== option.key; });
							syncDimensions(next.length ? next : dimensions);
						}
					});
				})),
				el('div', { className: 'wpspg-editor-carousel' },
					el('p', { className: 'wpspg-editor-section-title' }, t('carouselTitle', 'Carousel slides')),
					el('p', { className: 'wpspg-editor-help' }, t('carouselHelp', 'Add optional extra graphics. Text accepts Markdown; choose or upload a background image for each slide, or leave blank to reuse the featured image.')),
					carouselSlides.map(function (slide, index) {
						var slideImage = getCarouselSlideImage(slide);

						return el('div', { className: 'wpspg-editor-carousel-slide', key: index },
							el(TextareaControl, {
								label: t('slideTextLabel', 'Slide %d text', index + 2),
								help: t('slideTextHelp', 'Markdown formatting is accepted and converted for generated artwork.'),
								onChange: function (value) { updateCarouselSlide(index, 'text', value); },
								value: slide.text || ''
							}),
							el(TextControl, {
								label: t('slideBadgeLabel', 'Slide %d badge text', index + 2),
								help: t('slideBadgeHelp', 'Optional badge for this carousel slide; leave blank to reuse the main badge subtitle.'),
								maxLength: parseInt(config.maxBadgeLength || 120, 10),
								onChange: function (value) { updateCarouselSlide(index, 'badge', value); },
								value: slide.badge || ''
							}),
							el('div', { className: 'wpspg-editor-slide-background' },
								el('span', { className: 'wpspg-editor-slide-background-label' }, t('backgroundImageLabel', 'Background image')),
								slideImage && slideImage.url ? el('img', { alt: '', className: 'wpspg-editor-slide-background-preview', src: slideImage.url }) : null,
								el('span', { className: 'wpspg-editor-slide-background-name' }, slideImage ? slideImage.label : t('defaultImageText', 'Default post image')),
								el('div', { className: 'wpspg-editor-slide-background-actions' },
									el(Button, { variant: 'secondary', onClick: function () { chooseCarouselSlideImage(index); } }, config.chooseSlideImageText || 'Choose or upload background image'),
									slideImage ? el(Button, { variant: 'link', isDestructive: true, onClick: function () { removeCarouselSlideImage(index); } }, config.removeSlideImageText || 'Use default post image') : null
								)
							)
						);
					}),
					el(Button, { icon: 'plus', variant: 'secondary', onClick: addCarouselSlide }, t('addSlideText', 'Add carousel graphic'))
				),
				el('div', { className: 'wpspg-editor-sidebar-actions' },
					el(Button, {
						className: 'wpspg-editor-generate-button',
						href: generateUrl,
						variant: 'secondary',
						target: '_blank'
					}, config.buttonText || 'Generate social graphics'),
					config.hasGenerated && config.viewUrl ? el(Button, {
						className: 'wpspg-editor-view-button',
						href: config.viewUrl,
						variant: 'secondary',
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

		function drawPreview() {
			var selected = dimensionSelect.options[dimensionSelect.selectedIndex];
			var width = parseInt(selected.getAttribute('data-width') || '1200', 10);
			var height = parseInt(selected.getAttribute('data-height') || '630', 10);
			var padding = getNumber('border_padding', 20);
			var borderThickness = getNumber('border_thickness', 2);
			var borderRadius = getNumber('border_radius', 15);
			var frameLeft = padding;
			var frameTop = padding;
			var frameWidth = width - (padding * 2);
			var frameHeight = height - (padding * 2);
			var contentPadding = Math.max(24, Math.round(Math.min(width, height) * 0.035));
			var contentLeft = frameLeft + contentPadding;
			var contentRight = frameLeft + frameWidth - contentPadding;
			var textColor = normalizeHex(getFieldValue('text_color', '#ffffff'), '#ffffff');
			var accentColor = normalizeHex(getFieldValue('accent_color', '#ffffff'), '#ffffff');
			var overlayColor = normalizeHex(getFieldValue('overlay_color', '#000000'), '#000000');
			var sampleTitle = 'Sample post title for social graphics';
			var sampleBadge = 'CATEGORY · JULY 9, 2026';
			var urlText = String(getFieldValue('custom_site_url_text', '') || 'example.com');
			var titleSize = getNumber('title_font_size', 0) || Math.max(24, Math.round(width * 0.056));
			var badgeSize = getNumber('badge_font_size', 0) || Math.max(14, Math.round(width * 0.018));
			var urlSize = getNumber('url_font_size', 0) || Math.max(14, Math.round(width * 0.018));
			var gradient;
			var logoHeight;
			var logoWidth;
			var lines;
			var y;

			canvas.width = width;
			canvas.height = height;
			ctx.clearRect(0, 0, width, height);

			gradient = ctx.createLinearGradient(0, 0, width, height);
			gradient.addColorStop(0, '#55708f');
			gradient.addColorStop(0.5, '#32475f');
			gradient.addColorStop(1, '#182330');
			ctx.fillStyle = gradient;
			ctx.fillRect(0, 0, width, height);

			ctx.fillStyle = rgba(overlayColor, getNumber('overlay_opacity', 100));
			ctx.fillRect(0, 0, width, height);

			ctx.strokeStyle = accentColor;
			ctx.lineWidth = Math.max(1, borderThickness);
			ctx.setLineDash(getFieldValue('border_line_type', 'solid') === 'dashed' ? [30, 18] : (getFieldValue('border_line_type', 'solid') === 'dotted' ? [3, 15] : []));
			drawRoundedRect(frameLeft, frameTop, frameWidth, frameHeight, borderRadius);
			ctx.stroke();
			ctx.setLineDash([]);

			ctx.font = '700 ' + badgeSize + 'px sans-serif';
			ctx.textBaseline = 'alphabetic';
			var badgeWidth = Math.min(contentRight - contentLeft, ctx.measureText(sampleBadge).width + 28);
			var badgeHeight = badgeSize + 18;
			ctx.fillStyle = rgba(normalizeHex(getFieldValue('badge_background_color', '#000000'), '#000000'), getNumber('badge_background_opacity', 61));
			drawRoundedRect(contentLeft, frameTop + contentPadding, badgeWidth, badgeHeight, getNumber('badge_background_radius', 0));
			ctx.fill();
			ctx.fillStyle = textColor;
			ctx.fillText(sampleBadge, contentLeft + 14, frameTop + contentPadding + badgeSize + 9);

			ctx.font = '700 ' + titleSize + 'px sans-serif';
			lines = wrapCanvasText(sampleTitle, contentRight - contentLeft).slice(0, 3);
			y = frameTop + frameHeight - contentPadding - Math.max(logoReady ? Math.round(height * 0.055) : 0, urlSize) - 34 - (lines.length * titleSize * 1.18);
			ctx.fillStyle = textColor;
			lines.forEach(function (line) {
				y += titleSize * 1.18;
				ctx.fillText(line, contentLeft, y);
			});

			ctx.font = '600 ' + urlSize + 'px sans-serif';
			ctx.fillStyle = textColor;
			ctx.fillText(urlText, contentRight - ctx.measureText(urlText).width, frameTop + frameHeight - contentPadding);

			if (logoReady) {
				logoHeight = Math.max(28, Math.round(height * 0.055));
				logoWidth = Math.round(logoImage.width * (logoHeight / Math.max(1, logoImage.height)));
				ctx.drawImage(logoImage, contentLeft, frameTop + frameHeight - contentPadding - logoHeight, logoWidth, logoHeight);
			}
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
		initLivePreview();
		initEditorControls();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAdminControls);
	} else {
		initAdminControls();
	}
}());
