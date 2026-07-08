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
		var Fragment;
		var Button;
		var Modal;
		var TextControl;
		var CheckboxControl;
		var TextareaControl;
		var PluginDocumentSettingPanel;
		var slideMediaFrame;
		var registered = false;

		if (!window.wp || !window.wp.plugins || !window.wp.plugins.registerPlugin || !window.wp.element || !window.wp.components || !window.wp.editPost || !window.wp.editPost.PluginDocumentSettingPanel) {
			return false;
		}

		if (document.querySelector('.wpspg-editor-modal-button')) {
			return true;
		}

		el = window.wp.element.createElement;
		useState = window.wp.element.useState;
		Fragment = window.wp.element.Fragment;
		Button = window.wp.components.Button;
		Modal = window.wp.components.Modal;
		TextControl = window.wp.components.TextControl;
		CheckboxControl = window.wp.components.CheckboxControl;
		TextareaControl = window.wp.components.TextareaControl;
		PluginDocumentSettingPanel = window.wp.editPost.PluginDocumentSettingPanel;

		function SocialPostGraphicsModalPlugin() {
			var openState = useState(false);
			var isOpen = openState[0];
			var setOpen = openState[1];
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
			var targetState = useState('changed');
			var generationTarget = targetState[0];
			var setGenerationTarget = targetState[1];
			var statusState = useState('');
			var status = statusState[0];
			var setStatus = statusState[1];
			var busyState = useState(false);
			var busy = busyState[0];
			var setBusy = busyState[1];
			var refreshState = useState(0);
			var refreshKey = refreshState[0];
			var setRefreshKey = refreshState[1];

			function syncDimensions(nextDimensions) {
				setDimensions(nextDimensions);
				if (window.wp && window.wp.data && config.dimensionsMetaKey) {
					var meta = {}; meta[config.dimensionsMetaKey] = nextDimensions;
					window.wp.data.dispatch('core/editor').editPost({ meta: meta });
				}
			}
			function syncCarouselSlides(nextSlides) {
				var sanitizedSlides = sanitizeCarouselSlides(nextSlides);
				setCarouselSlides(sanitizedSlides);
				if (window.wp && window.wp.data && config.carouselMetaKey) {
					var meta = {}; meta[config.carouselMetaKey] = sanitizedSlides;
					window.wp.data.dispatch('core/editor').editPost({ meta: meta });
				}
			}
			function updateCarouselSlide(index, key, value) { var next = carouselSlides.map(function (slide) { return Object.assign({}, slide); }); next[index][key] = value; syncCarouselSlides(next); }
			function getAttachmentPreviewUrl(attachment) { var sizes = (attachment && attachment.sizes) || {}; return (sizes.medium && sizes.medium.url) || (sizes.thumbnail && sizes.thumbnail.url) || (attachment && (attachment.url || (sizes.full && sizes.full.url))) || ''; }
			function chooseCarouselSlideImage(index) {
				if (!window.wp || !window.wp.media) { return; }
				slideMediaFrame = window.wp.media({ button: { text: config.useSlideImageText || 'Use this background image' }, library: { type: 'image' }, multiple: false, title: config.chooseSlideImageText || 'Choose or upload background image' });
				slideMediaFrame.on('select', function () { var attachment = slideMediaFrame.state().get('selection').first(); var data = attachment ? attachment.toJSON() : null; var next = carouselSlides.map(function (slide) { return Object.assign({}, slide); }); if (!data) { return; } next[index].image_id = parseInt(data.id || 0, 10) || 0; next[index].image_url = getAttachmentPreviewUrl(data); next[index].image_label = data.title || data.filename || ('Image #' + next[index].image_id); syncCarouselSlides(next); });
				slideMediaFrame.open();
			}
			function getGenerationTargetOptions() { return [{ key: 'changed', label: config.changedOnlyText || 'Only new or changed graphics' }, { key: 'cover', label: config.coverOnlyText || 'Cover only' }].concat(carouselSlides.map(function (slide, index) { return { key: 'slide-' + (index + 2), label: 'Slide ' + (index + 2) + ' only' }; })); }
			function getGenerateSlideText(slideNumber) { return String(config.generateSlideText || 'Generate slide %d').replace('%d', slideNumber); }
			function generate(target) {
				var form = new window.FormData();
				var requestedTarget = target || generationTarget;
				form.append('action', 'wpspg_generate'); form.append('nonce', config.ajaxGenerateNonce || ''); form.append('post_id', config.postId || '0'); form.append('category_badge_text', limitBadgeText(badgeText)); form.append('wpspg_dimensions_submitted', '1'); form.append('wpspg_generation_target', requestedTarget);
				dimensions.forEach(function (dimension) { form.append('wpspg_dimensions[]', dimension); });
				setBusy(true); setStatus(config.generatingText || 'Generating graphics…');
				window.fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: form }).then(function (response) { return response.json(); }).then(function (payload) {
					if (!payload || !payload.success) { throw new Error((payload && payload.data && payload.data.message) || 'Generation failed.'); }
					setStatus((payload.data && payload.data.message) || (config.generationDoneText || 'Generation complete.'));
					setRefreshKey(Date.now());
				}).catch(function (error) { setStatus(error.message || 'Generation failed.'); }).finally(function () { setBusy(false); });
			}
			function onBadgeChange(value) { value = limitBadgeText(value); setBadgeText(value); syncBadgeMeta(value); }
			function toggleSource(sourceKey, checked) { var nextSources = Object.assign({}, sources); nextSources[sourceKey] = !!checked; setSources(nextSources); onBadgeChange(Object.keys(nextSources).filter(function (key) { return nextSources[key] && config.badgeSources[key] && config.badgeSources[key].value; }).map(function (key) { return config.badgeSources[key].value; }).join(' · ')); }

			var opener = el(PluginDocumentSettingPanel, { className: 'wpspg-editor-modal-panel', name: 'wpspg-social-post-graphics', title: config.panelTitle || 'Social Post Graphics' }, el(Button, { className: 'wpspg-editor-modal-button', isPrimary: true, onClick: function () { setOpen(true); } }, config.openModalText || 'Social post graphics'));
			return el(Fragment, {}, opener, isOpen ? el(Modal, { className: 'wpspg-editor-modal', title: config.modalTitle || 'Social Post Graphics', onRequestClose: function () { setOpen(false); } },
				el('div', { className: 'wpspg-editor-modal-layout' },
					el('div', { className: 'wpspg-editor-modal-controls' },
						el(TextControl, { label: config.badgeTextLabel || 'Badge subtitle', maxLength: parseInt(config.maxBadgeLength || 120, 10), onChange: onBadgeChange, value: badgeText }),
						el('div', { className: 'wpspg-editor-badge-sources' }, Object.keys(config.badgeSources || {}).map(function (sourceKey) { var source = config.badgeSources[sourceKey]; return el(CheckboxControl, { checked: !!sources[sourceKey], disabled: !source.value, key: sourceKey, label: source.label, onChange: function (checked) { toggleSource(sourceKey, checked); } }); })),
						el('div', { className: 'wpspg-editor-dimensions' }, el('p', {}, 'Graphics to generate'), (config.dimensionOptions || []).map(function (option) { return el(CheckboxControl, { checked: dimensions.indexOf(option.key) !== -1, key: option.key, label: option.label, onChange: function (checked) { var next = checked ? dimensions.concat([option.key]) : dimensions.filter(function (key) { return key !== option.key; }); syncDimensions(next.length ? next : dimensions); } }); })),
						el('div', { className: 'wpspg-editor-cover-generation wpspg-editor-target-box' }, el('p', { className: 'wpspg-editor-section-title' }, config.coverOnlyText || 'Cover only'), el('p', { className: 'wpspg-editor-help' }, config.coverGenerateHelpText || 'Generate only the cover graphic without changing the selected target above.'), el(Button, { className: 'wpspg-editor-target-generate-button', disabled: !config.postId || !badgeText || busy, isSecondary: true, isBusy: busy, onClick: function () { generate('cover'); } }, config.generateCoverText || 'Generate cover')),
						el('div', { className: 'wpspg-editor-carousel' }, el('p', { className: 'wpspg-editor-section-title' }, 'Carousel slides'), carouselSlides.map(function (slide, index) { return el('div', { className: 'wpspg-editor-carousel-slide', key: index }, el(TextareaControl, { label: 'Slide ' + (index + 2) + ' text', onChange: function (value) { updateCarouselSlide(index, 'text', value); }, value: slide.text || '' }), el(TextControl, { label: 'Slide ' + (index + 2) + ' badge text', onChange: function (value) { updateCarouselSlide(index, 'badge', value); }, value: slide.badge || '' }), el(Button, { isSecondary: true, onClick: function () { chooseCarouselSlideImage(index); } }, config.chooseSlideImageText || 'Choose or upload background image'), el(Button, { className: 'wpspg-editor-target-generate-button', disabled: !config.postId || !badgeText || busy, isSecondary: true, isBusy: busy, onClick: function () { generate('slide-' + (index + 2)); } }, getGenerateSlideText(index + 2))); }), el(Button, { icon: 'plus', isSecondary: true, onClick: function () { syncCarouselSlides(carouselSlides.concat([{ text: '', badge: '', image_id: 0 }])); } }, 'Add carousel graphic')),
						el('div', { className: 'wpspg-editor-generate-footer' }, el('label', { htmlFor: 'wpspg-editor-generation-target' }, config.generationTargetLabel || 'Generation target'), el('select', { className: 'wpspg-generation-target-input', id: 'wpspg-editor-generation-target', onChange: function (event) { setGenerationTarget(event.target.value); }, value: generationTarget }, getGenerationTargetOptions().map(function (option) { return el('option', { key: option.key, value: option.key }, option.label); })), el(Button, { className: 'wpspg-editor-generate-button', disabled: !config.postId || !badgeText || busy, isPrimary: true, isBusy: busy, onClick: function () { generate(); } }, config.buttonText || 'Generate social graphics'), status ? el('p', { className: busy ? 'wpspg-generation-status is-busy' : 'wpspg-generation-status' }, status) : null)
					),
					el('div', { className: 'wpspg-editor-modal-gallery' }, el('h2', {}, config.galleryTitle || 'Generated graphics media gallery'), el('iframe', { key: refreshKey, src: (config.viewUrl || '') + '&wpspg_modal=1&_=' + refreshKey, title: config.galleryTitle || 'Generated graphics media gallery' }))
				)
			) : null);
		}

		try { window.wp.plugins.registerPlugin('wpspg-social-post-graphics', { render: SocialPostGraphicsModalPlugin }); registered = true; } catch (error) { registered = true; }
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
