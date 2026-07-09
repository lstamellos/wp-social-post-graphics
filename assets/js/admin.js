(function () {
	'use strict';

	var config = window.WPSPG || {};
	var badgeInputClass = 'wpspg-editor-badge-input';

	function limitBadgeText(value) {
		var maxLength = parseInt(config.maxBadgeLength || 120, 10);
		return String(value || '').slice(0, maxLength);
	}

	function urlWithBadgeOptions(url, badgeText, dimensions, target) {
		var parsedUrl;

		if (!url) {
			return '';
		}

		try {
			parsedUrl = new URL(url, window.location.origin);
			parsedUrl.searchParams.set('category_badge_text', limitBadgeText(badgeText));
			parsedUrl.searchParams.delete('wpspg_dimensions[]');
			parsedUrl.searchParams.set('wpspg_dimensions_submitted', '1');
			parsedUrl.searchParams.set('wpspg_generation_target', target || getSelectedGenerationTarget());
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

	function getSelectedGenerationTarget() {
		var input = document.querySelector('.wpspg-generation-target-input, select[name="wpspg_generation_target"]');
		return input ? input.value : 'changed';
	}


	function updateGenerateButtonUrls(value) {
		var badgeText = limitBadgeText(value);
		var dimensions = getSelectedDimensions();
		var target = getSelectedGenerationTarget();
		var buttons = document.querySelectorAll('.wpspg-generate-button, .wpspg-editor-generate-button');

		buttons.forEach(function (button) {
			var baseUrl = button.getAttribute('data-wpspg-base-url') || button.href;
			button.setAttribute('data-wpspg-base-url', baseUrl);
			button.href = urlWithBadgeOptions(baseUrl, badgeText, dimensions, target);
			button.classList.toggle('disabled', !badgeText);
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

		document.querySelectorAll('.wpspg-badge-source-checkbox').forEach(function (checkbox) {
			checkbox.addEventListener('change', function () {
				var values = Array.prototype.slice.call(document.querySelectorAll('.wpspg-badge-source-checkbox:checked')).map(function (checked) { return checked.value; }).filter(Boolean);
				input.value = limitBadgeText(values.join(' · '));
				updateGenerateButtonUrls(input.value);
			});
		});

		document.querySelectorAll('input[name="wpspg_dimensions[]"], select[name="wpspg_generation_target"]').forEach(function (field) {
			field.addEventListener('change', function () { updateGenerateButtonUrls(input.value); });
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
			var targetState = useState('changed');
			var generationTarget = targetState[0];
			var setGenerationTarget = targetState[1];
			var carouselSlides = carouselState[0];
			var setCarouselSlides = carouselState[1];
			var generateUrl = urlWithBadgeOptions(config.generateUrl, badgeText, dimensions, generationTarget);

			function getGenerationTargetOptions() {
				return [{ key: 'changed', label: config.changedOnlyText || 'Only new or changed graphics' }, { key: 'cover', label: config.coverOnlyText || 'Cover only' }].concat(carouselSlides.map(function (slide, index) {
					return { key: 'slide-' + (index + 2), label: 'Slide ' + (index + 2) + ' only' };
				}));
			}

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
					return { id: selectedId, label: slide.image_label || ('Image #' + selectedId), url: slide.image_url };
				}

				selectedImage = (config.postImages || []).filter(function (image) { return parseInt(image.id || 0, 10) === selectedId; })[0];
				return selectedImage || { id: selectedId, label: 'Image #' + selectedId, url: '' };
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
					next[index].image_label = attachmentData.title || attachmentData.filename || ('Image #' + next[index].image_id);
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
				el('div', { className: 'wpspg-editor-dimensions' }, el('p', {}, 'Graphics to generate'), (config.dimensionOptions || []).map(function (option) {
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
					el('p', { className: 'wpspg-editor-section-title' }, 'Carousel slides'),
					el('p', { className: 'wpspg-editor-help' }, 'Add optional extra graphics. Text accepts Markdown; choose or upload a background image for each slide, or leave blank to reuse the featured image.'),
					carouselSlides.map(function (slide, index) {
						var slideImage = getCarouselSlideImage(slide);

						return el('div', { className: 'wpspg-editor-carousel-slide', key: index },
							el(TextareaControl, {
								label: 'Slide ' + (index + 2) + ' text',
								help: 'Markdown formatting is accepted and converted for generated artwork.',
								onChange: function (value) { updateCarouselSlide(index, 'text', value); },
								value: slide.text || ''
							}),
							el(TextControl, {
								label: 'Slide ' + (index + 2) + ' badge text',
								help: 'Optional badge for this carousel slide; leave blank to reuse the main badge subtitle.',
								maxLength: parseInt(config.maxBadgeLength || 120, 10),
								onChange: function (value) { updateCarouselSlide(index, 'badge', value); },
								value: slide.badge || ''
							}),
							el('div', { className: 'wpspg-editor-slide-background' },
								el('span', { className: 'wpspg-editor-slide-background-label' }, 'Background image'),
								slideImage && slideImage.url ? el('img', { alt: '', className: 'wpspg-editor-slide-background-preview', src: slideImage.url }) : null,
								el('span', { className: 'wpspg-editor-slide-background-name' }, slideImage ? slideImage.label : 'Default post image'),
								el('div', { className: 'wpspg-editor-slide-background-actions' },
									el(Button, { isSecondary: true, onClick: function () { chooseCarouselSlideImage(index); } }, config.chooseSlideImageText || 'Choose or upload background image'),
									slideImage ? el(Button, { isLink: true, isDestructive: true, onClick: function () { removeCarouselSlideImage(index); } }, config.removeSlideImageText || 'Use default post image') : null
								)
							)
						);
					}),
					el(Button, { icon: 'plus', isSecondary: true, onClick: addCarouselSlide }, 'Add carousel graphic')
				),
				el('div', { className: 'wpspg-editor-generation-target' },
					el('label', { htmlFor: 'wpspg-editor-generation-target' }, config.generationTargetLabel || 'Generation target'),
					el('select', {
						className: 'wpspg-generation-target-input',
						id: 'wpspg-editor-generation-target',
						onChange: function (event) { setGenerationTarget(event.target.value); },
						value: generationTarget
					}, getGenerationTargetOptions().map(function (option) {
						return el('option', { key: option.key, value: option.key }, option.label);
					}))
				),
				el('div', { className: 'wpspg-editor-sidebar-actions' },
					el(Button, {
						className: 'wpspg-editor-generate-button',
						disabled: !badgeText,
						href: badgeText ? generateUrl : undefined,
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
