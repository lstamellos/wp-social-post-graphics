/**
 * Canvas preview of a generated social graphic.
 *
 * Mirrors the layout logic of the PHP generator closely enough for a quick visual check.
 * Used by the settings page (sample image) and by the post editor (the post's own data).
 */
(function (window) {
	'use strict';

	function hex(value, fallback) {
		value = String(value || '').trim();
		return /^#[0-9a-f]{3}([0-9a-f]{3})?$/i.test(value) ? value : fallback;
	}

	function rgba(color, percent) {
		var c = hex(color, '#000000').replace('#', '');
		if (c.length === 3) {
			c = c.split('').map(function (ch) { return ch + ch; }).join('');
		}
		return 'rgba(' + parseInt(c.slice(0, 2), 16) + ',' + parseInt(c.slice(2, 4), 16) + ',' + parseInt(c.slice(4, 6), 16) + ',' + (Math.max(0, Math.min(100, percent)) / 100) + ')';
	}

	function num(value, fallback) {
		var n = parseInt(value, 10);
		return isFinite(n) ? n : fallback;
	}

	function roundRect(ctx, x, y, w, h, r) {
		r = Math.max(0, Math.min(r, w / 2, h / 2));
		ctx.beginPath();
		ctx.moveTo(x + r, y);
		ctx.lineTo(x + w - r, y);
		ctx.quadraticCurveTo(x + w, y, x + w, y + r);
		ctx.lineTo(x + w, y + h - r);
		ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
		ctx.lineTo(x + r, y + h);
		ctx.quadraticCurveTo(x, y + h, x, y + h - r);
		ctx.lineTo(x, y + r);
		ctx.quadraticCurveTo(x, y, x + r, y);
		ctx.closePath();
	}

	function imageSize(img) {
		return { w: img.naturalWidth || img.width || 1, h: img.naturalHeight || img.height || 1 };
	}

	function drawCover(ctx, img, x, y, w, h) {
		var s = imageSize(img);
		var scale = Math.max(w / s.w, h / s.h);
		var sw = w / scale;
		var sh = h / scale;
		ctx.drawImage(img, (s.w - sw) / 2, (s.h - sh) / 2, sw, sh, x, y, w, h);
	}

	function drawContain(ctx, img, x, y, w, h) {
		var s = imageSize(img);
		var scale = Math.min(w / s.w, h / s.h);
		var dw = s.w * scale;
		var dh = s.h * scale;
		ctx.drawImage(img, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh);
	}

	// Cheap blur: shrink the image a lot, then stretch it back with smoothing.
	function drawBlurred(ctx, img, x, y, w, h) {
		var small = window.document.createElement('canvas');
		small.width = Math.max(2, Math.round(w / 40));
		small.height = Math.max(2, Math.round(h / 40));
		small.getContext('2d').drawImage(img, 0, 0, small.width, small.height);
		ctx.imageSmoothingEnabled = true;
		ctx.imageSmoothingQuality = 'high';
		ctx.drawImage(small, x, y, w, h);
	}

	function wrap(ctx, text, maxWidth) {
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

	function overlay(ctx, w, h, s) {
		var dir = s.gradient_direction || 'top_to_bottom';
		var horizontal = dir === 'left_to_right' || dir === 'right_to_left' || dir === 'dark_center_light_edges_horizontal';
		var g = horizontal ? ctx.createLinearGradient(0, 0, w, 0) : ctx.createLinearGradient(0, 0, 0, h);
		var opacity = num(s.overlay_opacity, 100);
		var color = hex(s.overlay_color, '#000000');
		var stops = [0, 0.25, 0.5, 0.75, 1];
		stops.forEach(function (p) {
			var i;
			if (dir === 'bottom_to_top' || dir === 'right_to_left') {
				i = p;
			} else if (dir.indexOf('dark_center') === 0) {
				i = 1 - Math.min(1, Math.abs(p - 0.5) * 2);
			} else {
				i = 1 - p;
			}
			g.addColorStop(p, rgba(color, opacity * i));
		});
		ctx.fillStyle = g;
		ctx.fillRect(0, 0, w, h);
	}

	function drawByline(ctx, o, x, y, maxWidth, h, textColor, panel) {
		var avatars = (o.avatars && o.avatars.length) ? o.avatars : [null];
		var step = Math.round(h * 0.72);
		var total = h + step * (avatars.length - 1);
		var gap = Math.round(h * 0.27);
		var i;
		var cx;

		for (i = avatars.length - 1; i >= 0; i--) {
			cx = x + step * i + h / 2;
			ctx.save();
			ctx.beginPath();
			ctx.arc(cx, y + h / 2, h / 2, 0, Math.PI * 2);
			ctx.clip();
			ctx.fillStyle = avatars[i] ? '#ffffff' : panel;
			ctx.fillRect(cx - h / 2, y, h, h);
			if (avatars[i]) {
				drawCover(ctx, avatars[i], cx - h / 2, y, h, h);
			} else {
				ctx.fillStyle = '#ffffff';
				ctx.font = '700 ' + Math.round(h * 0.45) + 'px sans-serif';
				ctx.textAlign = 'center';
				ctx.fillText(String(o.author).charAt(0).toUpperCase(), cx, y + h * 0.66);
				ctx.textAlign = 'start';
			}
			ctx.restore();
			ctx.strokeStyle = '#ffffff';
			ctx.lineWidth = Math.max(2, h * 0.04);
			ctx.beginPath();
			ctx.arc(cx, y + h / 2, h / 2 - ctx.lineWidth / 2, 0, Math.PI * 2);
			ctx.stroke();
		}

		ctx.fillStyle = textColor;
		ctx.font = '400 ' + Math.round(h * 0.53) + 'px sans-serif';
		ctx.fillText(o.author, x + total + gap, y + h * 0.66, Math.max(1, maxWidth - total - gap));
	}

	/** A mostly white logo gets its white parts turned dark so it shows on the card. */
	function drawLogoOnLight(ctx, logo, x, y, w, h) {
		var c = document.createElement('canvas');
		var g = c.getContext('2d');
		var data;
		var p;
		var light = [];
		var visible = 0;
		var i;
		c.width = Math.max(1, Math.round(w));
		c.height = Math.max(1, Math.round(h));
		g.drawImage(logo, 0, 0, c.width, c.height);
		try {
			data = g.getImageData(0, 0, c.width, c.height);
		} catch (e) {
			ctx.drawImage(logo, x, y, w, h);
			return;
		}
		p = data.data;
		for (i = 0; i < p.length; i += 4) {
			if (p[i + 3] > 55) {
				visible++;
				if (Math.min(p[i], p[i + 1], p[i + 2]) > 150 && Math.max(p[i], p[i + 1], p[i + 2]) - Math.min(p[i], p[i + 1], p[i + 2]) < 50) {
					light.push(i);
				}
			}
		}
		if (light.length > visible * 0.3) {
			light.forEach(function (j) {
				p[j] = 14;
				p[j + 1] = 17;
				p[j + 2] = 22;
			});
			g.putImageData(data, 0, 0);
		}
		ctx.drawImage(c, x, y);
	}

	/** Heavy blur: draw a tiny copy and scale it up. */
	function drawSoft(ctx, img, w, h) {
		var small = document.createElement('canvas');
		small.width = Math.max(1, Math.round(w / 24));
		small.height = Math.max(1, Math.round(h / 24));
		small.getContext('2d').drawImage(img, 0, 0, small.width, small.height);
		ctx.save();
		ctx.imageSmoothingQuality = 'high';
		ctx.filter = 'blur(24px)';
		ctx.drawImage(small, -48, -48, w + 96, h + 96);
		ctx.restore();
	}

	/** White card layout: whole image over its blur, all text on a solid card. */
	function renderCard(ctx, o) {
		var s = o.settings || {};
		var W = o.width;
		var H = o.height;
		var safe = o.safe || { top: 0, right: 0, bottom: 0, left: 0 };
		var img = o.image;
		var side = W > H * 1.4;
		var u = Math.min(W, H) / 1080 * (side ? 1.25 : 1);
		var pad = 36 * u;
		var left = Math.max(pad, safe.left);
		var right = W - Math.max(pad, safe.right);
		var top = Math.max(pad, safe.top);
		var bottom = H - Math.max(pad, safe.bottom);
		var cardLeft = side ? W * 0.47 : left;
		var x = cardLeft + 44 * u;
		var content = right - 44 * u - x;
		var accent = hex(s.card_accent_color, '#00a1b9');
		var badgeH = o.badge ? 56 * u : 0;
		var bylineH = o.author ? 60 * u : 0;
		var chrome = 44 * u + badgeH + (badgeH ? 26 * u : 0) + (bylineH ? 88 * u : 0) + (34 + 52 + 36) * u;
		var preferred = (bottom - top) * (side ? 1 : (H > W * 1.6 ? 0.56 : 0.6));
		var size = 70 * u;
		var lines;
		var cardTop;
		var y;
		var i;

		for (; ; size -= 2) {
			ctx.font = '900 ' + size + 'px sans-serif';
			lines = wrap(ctx, o.title, content);
			if (chrome + lines.length * size * 1.2 <= preferred || size <= 44 * u) {
				break;
			}
		}
		cardTop = side ? top : bottom - chrome - lines.length * size * 1.2;

		if (img) {
			var boxW = side ? cardLeft - 24 * u - left : right - left;
			var boxH = side ? bottom - top : cardTop - 24 * u - top;
			var dim = imageSize(img);
			var scale = Math.min(boxW / dim.w, boxH / dim.h);
			var pw = dim.w * scale;
			var ph = dim.h * scale;
			var px = left + (boxW - pw) / 2;
			var py = top + (boxH - ph) / 2;
			drawSoft(ctx, img, W, H);
			ctx.save();
			roundRect(ctx, px, py, pw, ph, 32 * u);
			ctx.clip();
			ctx.drawImage(img, px, py, pw, ph);
			ctx.restore();
		}

		ctx.fillStyle = rgba('#ffffff', num(s.card_opacity, 100));
		roundRect(ctx, cardLeft, cardTop, right - cardLeft, bottom - cardTop, 32 * u);
		ctx.fill();
		y = cardTop + 44 * u;
		ctx.textBaseline = 'alphabetic';

		if (o.badge) {
			ctx.font = '900 ' + 30 * u + 'px sans-serif';
			var bw = Math.min(content, ctx.measureText(o.badge).width + 48 * u);
			ctx.fillStyle = rgba(accent, 15);
			roundRect(ctx, x, y, bw, badgeH, badgeH / 2);
			ctx.fill();
			ctx.fillStyle = '#005460';
			ctx.fillText(o.badge, x + 24 * u, y + 38 * u, bw - 48 * u);
			y += badgeH + 26 * u;
		}

		ctx.fillStyle = '#0e1116';
		ctx.font = '900 ' + size + 'px sans-serif';
		for (i = 0; i < lines.length; i++) {
			ctx.fillText(lines[i], x, y + i * size * 1.2 + size * 0.92, content);
		}

		var footerTop = bottom - 88 * u;
		if (o.author) {
			drawByline(ctx, o, x, footerTop - 34 * u - bylineH, content, bylineH, '#0e1116', accent);
		}
		ctx.fillStyle = '#4f5663';
		ctx.font = '400 ' + 32 * u + 'px sans-serif';
		var url = String(o.urlText || '').replace(/^https?:\/\//i, '').replace(/\/$/, '');
		ctx.fillText(url, x + content - ctx.measureText(url).width, footerTop + 36 * u);
		if (o.logo) {
			var ls = imageSize(o.logo);
			drawLogoOnLight(ctx, o.logo, x, footerTop, ls.w * (52 * u / ls.h), 52 * u);
		}
	}

	// The editor and get_the_title() hand over text with HTML entities (&amp;), which a canvas draws literally.
	function decodeEntities(value) {
		var node = window.document.createElement('textarea');
		node.innerHTML = String(value || '');
		return node.value;
	}

	/**
	 * Render a preview.
	 *
	 * @param {HTMLCanvasElement} canvas Target.
	 * @param {Object} o Options: width, height, safe {top,right,bottom,left}, image, logo, title, badge, urlText, author, avatars, layout, direction, settings.
	 */
	function render(canvas, o) {
		o = Object.assign({}, o, { title: decodeEntities(o.title), badge: decodeEntities(o.badge) });
		var ctx = canvas.getContext('2d');
		var s = o.settings || {};
		var W = o.width;
		var H = o.height;
		var safe = o.safe || { top: 0, right: 0, bottom: 0, left: 0 };
		var pad = num(s.border_padding, 20);
		var fl = safe.left + pad;
		var ft = safe.top + pad;
		var fr = W - safe.right - pad;
		var fb = H - safe.bottom - pad;
		var radius = num(s.border_radius, 15);
		var layout = o.layout || s.image_display_mode || 'fit_width_cropped';
		var textColor = hex(s.text_color, '#ffffff');
		var panel = hex(s.panel_color, '#14315c');
		var inner = Math.max(24, Math.round(Math.min(W, H) * 0.035));
		var textLeft = fl;
		var textTop = ft;
		var img = o.image;
		var fw;
		var fh;
		var dir;
		var rw;
		var rh;

		if (fr <= fl) { fl = pad; fr = W - pad; }
		if (fb <= ft) { ft = pad; fb = H - pad; }
		fw = fr - fl;
		fh = fb - ft;
		textLeft = fl;
		textTop = ft;

		canvas.width = W;
		canvas.height = H;
		ctx.clearRect(0, 0, W, H);
		ctx.fillStyle = '#222';
		ctx.fillRect(0, 0, W, H);

		if (layout === 'photo_card') {
			renderCard(ctx, o);
			return;
		}

		if (layout === 'split_panel') {
			dir = o.direction || s.split_direction || 'auto';
			if (dir !== 'side' && dir !== 'stack') {
				dir = fw >= fh * 1.2 ? 'side' : 'stack';
			}
			ctx.fillStyle = panel;
			ctx.fillRect(0, 0, W, H);
			ctx.save();
			roundRect(ctx, fl, ft, fw, fh, radius);
			ctx.clip();
			ctx.fillStyle = panel;
			ctx.fillRect(fl, ft, fw, fh);
			if (dir === 'side') {
				rw = Math.round(fw * 0.5);
				rh = fh;
				textLeft = fl + rw;
			} else {
				rw = fw;
				rh = Math.round(fh * 0.58);
				textTop = ft + rh;
			}
			if (img) {
				ctx.save();
				ctx.beginPath();
				ctx.rect(fl, ft, rw, rh);
				ctx.clip();
				drawBlurred(ctx, img, fl, ft, rw, rh);
				drawContain(ctx, img, fl, ft, rw, rh);
				ctx.restore();
			}
			ctx.restore();
		} else if (layout === 'typographic') {
			ctx.fillStyle = panel;
			ctx.fillRect(0, 0, W, H);
			if (img && s.typographic_texture !== false && s.typographic_texture !== '' && s.typographic_texture !== '0') {
				ctx.globalAlpha = 0.2;
				drawBlurred(ctx, img, 0, 0, W, H);
				ctx.globalAlpha = 1;
			}
			if (img && s.typographic_thumbnail !== false && s.typographic_thumbnail !== '' && s.typographic_thumbnail !== '0') {
				var t = Math.max(48, Math.round(Math.min(fw, fh) * 0.2));
				var margin = Math.max(24, Math.round(Math.min(W, H) * 0.05));
				ctx.save();
				ctx.beginPath();
				ctx.arc(fr - margin - t / 2, ft + margin + t / 2, t / 2, 0, Math.PI * 2);
				ctx.clip();
				drawCover(ctx, img, fr - margin - t, ft + margin, t, t);
				ctx.restore();
				ctx.strokeStyle = hex(s.accent_color, '#ffffff');
				ctx.lineWidth = 1;
				ctx.beginPath();
				ctx.arc(fr - margin - t / 2, ft + margin + t / 2, t / 2, 0, Math.PI * 2);
				ctx.stroke();
			}
		} else {
			if (img) {
				if (layout === 'centered_contained_blur') {
					drawBlurred(ctx, img, 0, 0, W, H);
					drawContain(ctx, img, 0, 0, W, H);
				} else if (layout === 'contained_in_frame_blur') {
					drawBlurred(ctx, img, 0, 0, W, H);
					drawContain(ctx, img, fl, ft, fw, fh);
				} else {
					drawCover(ctx, img, 0, 0, W, H);
				}
			}
			overlay(ctx, W, H, s);
		}

		// Frame.
		ctx.strokeStyle = hex(s.accent_color, '#ffffff');
		ctx.lineWidth = Math.max(1, num(s.border_thickness, 2));
		ctx.setLineDash(s.border_line_type === 'dashed' ? [30, 18] : (s.border_line_type === 'dotted' ? [3, 15] : []));
		roundRect(ctx, fl, ft, fw, fh, radius);
		ctx.stroke();
		ctx.setLineDash([]);

		// Text block.
		var contentLeft = textLeft + inner;
		var contentRight = fr - inner;
		var contentWidth = Math.max(1, contentRight - contentLeft);
		var badgeSize = num(s.badge_font_size, 0) || Math.max(14, Math.round(W * 0.018));
		var urlSize = num(s.url_font_size, 0) || Math.max(14, Math.round(W * 0.018));
		var titleSize = num(s.title_font_size, 0) || Math.max(24, Math.round(W * 0.056));
		var badgeTop = textTop + inner;
		var badgeH = badgeSize + 18;
		var footerH = Math.max(o.logo ? Math.max(28, Math.round(H * 0.055)) : 0, urlSize) + Math.max(18, Math.round(H * 0.012));
		var gap = Math.max(18, Math.round(H * 0.02));
		var titleTop = badgeTop + badgeH + gap;
		var bylineH = o.author ? Math.max(44, Math.round(Math.min(W, H) * 0.056)) : 0;
		var titleBottom = Math.max(badgeTop + badgeH + gap, fb - inner - footerH - gap - (bylineH ? bylineH + gap : 0));
		var areaH = Math.max(1, titleBottom - titleTop);
		var lines;
		var lineH;
		var maxLines;
		var y;

		ctx.textBaseline = 'alphabetic';
		if (o.badge) {
			ctx.font = '700 ' + badgeSize + 'px sans-serif';
			var bw = Math.min(contentWidth, ctx.measureText(o.badge).width + 28);
			ctx.fillStyle = rgba(s.badge_background_color || '#000000', num(s.badge_background_opacity, 61));
			roundRect(ctx, contentLeft, badgeTop, bw, badgeH, num(s.badge_background_radius, 0));
			ctx.fill();
			ctx.fillStyle = textColor;
			ctx.fillText(o.badge, contentLeft + 14, badgeTop + badgeSize + 9, contentWidth - 28);
		}

		ctx.font = '700 ' + titleSize + 'px sans-serif';
		for (; ; titleSize = Math.max(10, titleSize - 2)) {
			ctx.font = '700 ' + titleSize + 'px sans-serif';
			lines = wrap(ctx, o.title, contentWidth);
			lineH = titleSize * 1.22;
			var wordsFit = String(o.title || '').split(/\s+/).every(function (word) {
				return ctx.measureText(word).width <= contentWidth;
			});
			if ((lines.length * lineH <= areaH && wordsFit) || titleSize <= 10) {
				break;
			}
		}
		maxLines = Math.max(1, Math.floor(areaH / lineH));
		lines = lines.slice(0, maxLines);
		var align = s.title_vertical_alignment || 'bottom';
		var block = lines.length * lineH;
		y = align === 'top' ? titleTop : (align === 'middle' ? titleTop + Math.max(0, (areaH - block) / 2) : titleTop + Math.max(0, areaH - block));
		ctx.fillStyle = textColor;
		lines.forEach(function (line) {
			y += lineH;
			ctx.fillText(line, contentLeft, y - titleSize * 0.22, contentWidth);
		});

		if (bylineH) {
			drawByline(ctx, o, contentLeft, titleBottom + gap, contentWidth, bylineH, textColor, panel);
		}

		// Footer: logo and URL.
		ctx.font = '600 ' + urlSize + 'px sans-serif';
		ctx.fillStyle = textColor;
		if (o.urlText) {
			var uw = ctx.measureText(o.urlText).width;
			ctx.fillText(o.urlText, contentRight - uw, fb - inner);
		}
		if (o.logo) {
			var lh = Math.max(28, Math.round(H * 0.055));
			var ls = imageSize(o.logo);
			ctx.drawImage(o.logo, contentLeft, fb - inner - lh, Math.round(ls.w * (lh / ls.h)), lh);
		}
	}

	window.WPSPGPreview = { render: render };
}(window));
