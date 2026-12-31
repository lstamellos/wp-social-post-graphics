/**
 * Block editor interface: a compact sidebar panel that opens a full-window graphics studio.
 */
(function (window) {
	'use strict';

	var config = window.WPSPG || {};
	var shared = window.WPSPGEditor;
	var wp = window.wp || {};

	if (!shared || !config.isBlockEditor || !config.postId || !wp.plugins || !wp.element || !wp.components || !wp.data) {
		return;
	}

	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	if (!Panel) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useSelect = wp.data.useSelect;
	var Button = wp.components.Button;
	var CheckboxControl = wp.components.CheckboxControl;
	var Modal = wp.components.Modal;
	var Notice = wp.components.Notice;
	var SelectControl = wp.components.SelectControl;
	var Spinner = wp.components.Spinner;
	var TextControl = wp.components.TextControl;
	var TextareaControl = wp.components.TextareaControl;
	var strings = config.studio || {};
	var maxLength = parseInt(config.maxBadgeLength || 120, 10);

	function t(key, fallback, number) {
		return String(config[key] || fallback).replace('%d', number === undefined ? '' : number);
	}

	function copySlides(slides) {
		return slides.map(function (slide) { return Object.assign({}, slide); });
	}

	function slidesForMeta(slides) {
		return slides.map(function (slide) {
			return {
				text: String(slide.text || '').slice(0, 1200),
				badge: shared.limitBadgeText(slide.badge || ''),
				image_id: parseInt(slide.image_id || 0, 10) || 0
			};
		}).slice(0, 10);
	}

	function editMeta(key, value) {
		var meta = {};
		if (key) {
			meta[key] = value;
			wp.data.dispatch('core/editor').editPost({ meta: meta });
		}
	}

	function request(action, fields) {
		var body = new window.FormData();
		body.append('action', action);
		body.append('post_id', config.postId);
		body.append('nonce', config.generateNonce);
		(fields || []).forEach(function (field) { body.append(field[0], field[1]); });

		return window.fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (response) {
				if (!response || !response.success) {
					throw new Error((response && response.data && response.data.message) || strings.failed);
				}
				return response.data;
			}, function () { throw new Error(strings.failed); });
	}

	function download(graphic) {
		var link = window.document.createElement('a');
		link.href = graphic.url;
		link.download = graphic.file;
		window.document.body.appendChild(link);
		link.click();
		link.remove();
	}

	// One ZIP means one save dialog, even in browsers that ask where to save each file.
	function downloadAll(graphics) {
		if (graphics.length === 1) {
			download(graphics[0]);
			return;
		}
		download({
			url: config.ajaxUrl + '?action=wpspg_download_all&post_id=' + encodeURIComponent(config.postId) + '&nonce=' + encodeURIComponent(config.generateNonce),
			file: 'social-graphics-' + config.postId + '.zip'
		});
	}

	function Preview(props) {
		var canvasRef = useRef(null);
		var state = props.state;

		useEffect(function () {
			if (canvasRef.current) {
				shared.drawPostPreview(canvasRef.current, props.option, state);
			}
		}, [props.option.key, state.layout, state.direction, state.badge, state.title, state.imageUrl, state.showAuthor, state.version]);

		return el('button', { type: 'button', className: 'wpspg-studio-preview', onClick: props.onClick, 'aria-label': strings.enlarge + ': ' + props.option.label },
			el('canvas', { ref: canvasRef })
		);
	}

	function SlideEditor(props) {
		var slide = props.slide;
		var index = props.index;
		var selectedId = parseInt(slide.image_id || 0, 10) || 0;
		var saved = (config.postImages || []).filter(function (image) { return parseInt(image.id, 10) === selectedId; })[0];
		var media = useSelect(function (select) {
			return selectedId && !saved && !slide.image_url ? select('core').getMedia(selectedId) : null;
		}, [selectedId]);
		var url = selectedId ? (slide.image_url || (saved && saved.url) || (media && media.source_url) || '') : '';
		var label = selectedId
			? (slide.image_label || (saved && saved.label) || t('imageNumberText', 'Image #%d', selectedId))
			: t('defaultImageText', 'Default post image');

		function chooseImage() {
			if (typeof wp.media !== 'function') {
				return;
			}
			var frame = wp.media({
				button: { text: t('useSlideImageText', 'Use this background image') },
				library: { type: 'image' },
				multiple: false,
				title: t('chooseSlideImageText', 'Choose or upload background image')
			});
			frame.on('select', function () {
				var selected = frame.state().get('selection').first();
				var data = selected && selected.toJSON();
				var sizes;
				if (!data) {
					return;
				}
				sizes = data.sizes || {};
				props.onChange({
					image_id: parseInt(data.id, 10) || 0,
					image_url: (sizes.medium || sizes.thumbnail || {}).url || data.url,
					image_label: data.title || data.filename || ''
				});
			});
			frame.open();
		}

		return el('div', { className: 'wpspg-studio-slide' },
			el('div', { className: 'wpspg-studio-slide-image' },
				url ? el('img', { alt: '', src: url }) : null,
				el('span', null, label),
				el(Button, { variant: 'secondary', onClick: chooseImage }, t('chooseSlideImageText', 'Choose or upload background image')),
				selectedId ? el(Button, { variant: 'link', isDestructive: true, onClick: function () { props.onChange({ image_id: 0, image_url: '', image_label: '' }); } }, t('removeSlideImageText', 'Use default post image')) : null
			),
			el('div', { className: 'wpspg-studio-slide-fields' },
				el(TextareaControl, {
					label: t('slideTextLabel', 'Slide %d text', index + 2),
					help: t('slideTextHelp', 'Markdown formatting is accepted and converted for generated artwork.'),
					rows: 4,
					value: slide.text || '',
					onChange: function (value) { props.onChange({ text: value }); }
				}),
				el(TextControl, {
					label: t('slideBadgeLabel', 'Slide %d badge text', index + 2),
					help: t('slideBadgeHelp', 'Optional badge for this carousel slide; leave blank to reuse the main badge subtitle.'),
					maxLength: maxLength,
					value: slide.badge || '',
					onChange: function (value) { props.onChange({ badge: value }); }
				}),
				el(Button, { variant: 'link', isDestructive: true, onClick: props.onRemove }, t('removeSlideText', 'Remove slide'))
			)
		);
	}

	function Studio() {
		var badge = useState(shared.limitBadgeText(config.badgeText || ''));
		var dimensions = useState(config.dimensions || []);
		var slides = useState((config.carouselSlides || []).slice(0, 10));
		var layout = useState(String(config.layout || ''));
		var direction = useState(String(config.splitDirection || ''));
		var author = useState(!!config.showAuthor);
		var remote = useState({ graphics: config.graphics || [], previewData: config.previewData || {}, badgeSources: config.badgeSources || {}, version: 0 });
		var open = useState(false);
		var tab = useState('formats');
		var zoomed = useState('');
		var busy = useState('');
		var messages = useState(null);

		var post = useSelect(function (select) {
			var editor = select('core/editor');
			var mediaId = editor.getEditedPostAttribute('featured_media');
			var media = mediaId ? select('core').getMedia(mediaId) : null;
			var sizes = media && media.media_details && media.media_details.sizes;
			return {
				hasImage: !!mediaId,
				imageUrl: media ? ((sizes && sizes.large && sizes.large.source_url) || media.source_url || '') : '',
				title: editor.getEditedPostAttribute('title') || '',
				dirty: editor.isEditedPostDirty() || editor.isEditedPostNew(),
				live: ['publish', 'future', 'private'].indexOf(editor.getCurrentPostAttribute('status')) !== -1,
				saving: editor.isSavingPost()
			};
		}, []);

		var data = remote[0].previewData;
		var graphics = remote[0].graphics;
		var previewState = {
			layout: layout[0],
			direction: direction[0],
			showAuthor: author[0],
			badge: badge[0] || data.badge || '',
			title: post.title || strings.untitled,
			imageUrl: post.hasImage ? (post.imageUrl || data.imageUrl || '') : '',
			version: remote[0].version
		};

		// The preview renderer reads logo, site text and authors from here.
		config.previewData = data;

		function applyRemote(response) {
			remote[1](function (current) {
				return {
					graphics: response.graphics || [],
					previewData: response.previewData || current.previewData,
					badgeSources: response.badgeSources || current.badgeSources,
					version: current.version + 1
				};
			});
		}

		// The studio only opens on a saved post, so it never works from a mix of saved and unsaved content.
		function openStudio(startTab) {
			if (post.dirty || post.saving) {
				return;
			}
			tab[1](startTab || 'formats');
			zoomed[1]('');
			open[1](true);
			// Categories, authors or graphics made on publish may have changed since the page loaded.
			request('wpspg_studio_state').then(applyRemote, function () {});
		}

		function setBadge(value) {
			value = shared.limitBadgeText(value);
			badge[1](value);
			editMeta(config.badgeMetaKey, value);
		}

		function setDimension(key, checked) {
			var next = checked ? dimensions[0].concat([key]) : dimensions[0].filter(function (item) { return item !== key; });
			if (next.length) {
				dimensions[1](next);
				editMeta(config.dimensionsMetaKey, next);
			}
		}

		function setSlides(next) {
			slides[1](next);
			editMeta(config.carouselMetaKey, slidesForMeta(next));
		}

		function fields() {
			return [
				['category_badge_text', badge[0]],
				['wpspg_show_author', author[0] ? '1' : '0'],
				['wpspg_dimensions_submitted', '1'],
				['wpspg_layout_submitted', '1'],
				['wpspg_layout', layout[0]],
				['wpspg_split_direction', direction[0]]
			].concat(dimensions[0].map(function (key) { return ['wpspg_dimensions[]', key]; }));
		}

		function generate() {
			var saved = Promise.resolve();
			messages[1](null);

			// Generation reads the saved post (title, image, slides), so unsaved edits are saved first.
			if (post.dirty) {
				busy[1](strings.saving);
				saved = Promise.resolve(wp.data.dispatch('core/editor').savePost()).then(function () {
					var editor = wp.data.select('core/editor');
					if (editor.didPostSaveRequestFail && editor.didPostSaveRequestFail()) {
						throw new Error(strings.saveFailed);
					}
				});
			}

			saved.then(function () {
				busy[1](strings.generating);
				return request('wpspg_generate_ajax', fields());
			}).then(function (response) {
				applyRemote(response);
				busy[1]('');
				messages[1]({
					status: response.count ? ((response.messages || []).length ? 'warning' : 'success') : 'error',
					text: [response.count ? String(strings.done).replace('%d', response.count) : strings.noneDone].concat(response.messages || [])
				});
				if (response.count) {
					tab[1]('ready');
				}
			}).catch(function (error) {
				busy[1]('');
				messages[1]({ status: 'error', text: [error.message || strings.failed] });
			});
		}

		function formatsTab() {
			var options = (config.dimensionOptions || []).filter(function (option) { return !zoomed[0] || option.key === zoomed[0]; });

			return el(Fragment, null,
				post.hasImage ? null : el('p', { className: 'wpspg-editor-help' }, t('previewNoImageText', 'Set a featured image to see the full preview.')),
				zoomed[0] ? el(Button, { variant: 'link', onClick: function () { zoomed[1](''); } }, strings.back) : null,
				el('div', { className: 'wpspg-studio-formats' + (zoomed[0] ? ' is-zoomed' : '') }, options.map(function (option) {
					var checked = dimensions[0].indexOf(option.key) !== -1;
					return el('figure', { key: option.key, className: checked ? '' : 'is-off' },
						el(Preview, { option: option, state: previewState, onClick: function () { zoomed[1](zoomed[0] ? '' : option.key); } }),
						el(CheckboxControl, { checked: checked, label: option.label, onChange: function (value) { setDimension(option.key, value); } })
					);
				})),
				el('p', { className: 'wpspg-editor-help' }, t('previewNoteText', 'Approximate preview of this post.'))
			);
		}

		function carouselTab() {
			return el('div', { className: 'wpspg-studio-carousel' },
				el('p', { className: 'wpspg-editor-help' }, t('carouselHelp', 'Add optional extra graphics.')),
				slides[0].map(function (slide, index) {
					return el(SlideEditor, {
						key: index,
						index: index,
						slide: slide,
						onChange: function (change) {
							var next = copySlides(slides[0]);
							Object.assign(next[index], change);
							setSlides(next);
						},
						onRemove: function () { setSlides(slides[0].filter(function (item, i) { return i !== index; })); }
					});
				}),
				slides[0].length < 10 ? el(Button, { variant: 'secondary', onClick: function () { setSlides(slides[0].concat([{ text: '', badge: '', image_id: 0 }])); } }, t('addSlideText', 'Add carousel graphic')) : null
			);
		}

		function readyTab() {
			if (!graphics.length) {
				return el('p', { className: 'wpspg-editor-help' }, strings.empty);
			}

			return el(Fragment, null,
				el('div', { className: 'wpspg-studio-ready-actions' },
					el(Button, { variant: 'secondary', onClick: function () { downloadAll(graphics); } }, strings.downloadAll),
					el(Button, { variant: 'link', href: config.viewUrl, target: '_blank' }, strings.library)
				),
				el('div', { className: 'wpspg-studio-ready' }, graphics.map(function (graphic) {
					return el('figure', { key: graphic.id },
						el('a', { href: graphic.url, target: '_blank', rel: 'noopener', 'aria-label': strings.view + ': ' + graphic.label }, el('img', { alt: graphic.label, src: graphic.thumb })),
						el('figcaption', null, graphic.label),
						el('a', { href: graphic.url, download: graphic.file }, strings.download)
					);
				}))
			);
		}

		function settings() {
			var sources = remote[0].badgeSources || {};

			return el('div', { className: 'wpspg-studio-settings' },
				el('div', { className: 'wpspg-studio-fields' },
					el(TextControl, {
						label: t('badgeTextLabel', 'Badge text'),
						help: t('badgeHelp', 'Optional. Leave blank to use the post category.'),
						maxLength: maxLength,
						value: badge[0],
						onChange: setBadge
					}),
					el('div', { className: 'wpspg-studio-sources' }, Object.keys(sources).map(function (key) {
						return el(Button, {
							key: key,
							variant: 'secondary',
							isSmall: true,
							disabled: !sources[key].value,
							onClick: function () { setBadge(sources[key].value); }
						}, sources[key].label);
					})),
					el(SelectControl, {
						label: t('layoutLabel', 'Layout'),
						value: layout[0],
						options: (config.layoutOptions || []).map(function (option) { return { value: option.key, label: option.label }; }),
						onChange: function (value) { layout[1](value); editMeta(config.layoutMetaKey, value); }
					}),
					shared.effectiveLayout(layout[0]) === 'split_panel' ? el(SelectControl, {
						label: t('panelDirectionLabel', 'Panel direction'),
						value: direction[0],
						options: (config.splitDirectionOptions || []).map(function (option) { return { value: option.key, label: option.label }; }),
						onChange: function (value) { direction[1](value); editMeta(config.splitDirectionMetaKey, value); }
					}) : null,
					el(CheckboxControl, {
						label: t('showAuthorLabel', 'Show author (avatar and name)'),
						checked: author[0],
						onChange: function (value) { author[1](value); editMeta(config.showAuthorMetaKey, value); }
					})
				),
				el('div', { className: 'wpspg-studio-actions' },
					messages[0] ? el(Notice, { status: messages[0].status, isDismissible: false }, messages[0].text.map(function (line, index) { return el('div', { key: index }, line); })) : null,
					post.hasImage ? null : el('p', { className: 'wpspg-editor-help' }, strings.needImage),
					el(Button, {
						variant: 'primary',
						className: 'wpspg-studio-generate',
						disabled: !post.hasImage || !!busy[0] || post.saving,
						onClick: generate
					}, busy[0] ? el(Fragment, null, el(Spinner), busy[0]) : (!post.dirty ? strings.generate : (post.live ? strings.updateGenerate : strings.saveGenerate)))
				)
			);
		}

		var tabs = [
			['formats', strings.formats],
			['carousel', strings.carousel + (slides[0].length ? ' (' + slides[0].length + ')' : '')],
			['ready', strings.ready + (graphics.length ? ' (' + graphics.length + ')' : '')]
		];

		// The modal sits outside the panel, so it stays open if the sidebar closes (narrow screens).
		var panel = el(Panel, { className: 'wpspg-editor-sidebar-panel', name: 'wpspg-social-post-graphics', title: t('panelTitle', 'Social Post Graphics') },
			graphics.length ? el('button', { type: 'button', className: 'wpspg-panel-thumbs', disabled: post.dirty || post.saving, onClick: function () { openStudio('ready'); }, 'aria-label': strings.ready },
				graphics.slice(0, 4).map(function (graphic) { return el('img', { key: graphic.id, alt: '', src: graphic.thumb }); })
			) : null,
			el(Button, { variant: 'primary', className: 'wpspg-panel-open', disabled: post.dirty || post.saving, onClick: function () { openStudio('formats'); } }, strings.open),
			post.dirty && !post.saving ? el('p', { className: 'wpspg-editor-help wpspg-panel-unsaved' }, strings.unsaved) : null
		);

		return el(Fragment, null,
			panel,
			open[0] ? el(Modal, {
				title: t('panelTitle', 'Social Post Graphics'),
				className: 'wpspg-studio',
				shouldCloseOnClickOutside: false,
				onRequestClose: function () { open[1](false); }
			},
				el('div', { className: 'wpspg-studio-body' },
					el('div', { className: 'wpspg-studio-stage' },
						el('div', { className: 'wpspg-studio-tabs', role: 'tablist' }, tabs.map(function (item) {
							return el('button', { key: item[0], type: 'button', role: 'tab', 'aria-selected': tab[0] === item[0], onClick: function () { tab[1](item[0]); } }, item[1]);
						})),
						el('div', { className: 'wpspg-studio-content', role: 'tabpanel' },
							tab[0] === 'carousel' ? carouselTab() : (tab[0] === 'ready' ? readyTab() : formatsTab())
						)
					),
					settings()
				)
			) : null
		);
	}

	wp.plugins.registerPlugin('wpspg-social-post-graphics', { render: Studio });
}(window));
