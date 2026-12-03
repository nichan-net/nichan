/*
 * upload-selection.js - makes upload fields in post form more compact
 * https://github.com/vichan-devel/Tinyboard/blob/master/js/upload-selection.js
 *
 * Released under the MIT license
 * Copyright (c) 2014 Marcin Łabanowski <marcin@6irc.net>
 *
 * Usage:
 *   $config['additional_javascript'][] = 'js/jquery.min.js';
 *   $config['additional_javascript'][] = 'js/nichan-draw.js';
 *   $config['additional_javascript'][] = 'js/upload-selection.js';
 *                                                  
 */

$(function(){
  var enabled_file = true;
  var enabled_url = $("#upload_url").length > 0;
  var enabled_embed = $("#upload_embed").length > 0;
  var picker = document.querySelector('#upload .nichan-stickers');
  var can_draw = typeof window.nichanOpenPaint === 'function';
  var previewTimer, stickerPreview;

  function hideStickerPreview() {
    clearTimeout(previewTimer);
    if (stickerPreview) {
      stickerPreview.remove();
      stickerPreview = null;
    }
  }

  function showStickerPreview(label, img, original) {
    if (!label.matches(':hover') || !picker.getClientRects().length) return;
    var rect = label.getBoundingClientRect();
    var vw = document.documentElement.clientWidth, vh = document.documentElement.clientHeight;
    var gap = 8;
    var left = rect.left - gap, right = vw - rect.right - gap;
    var above = rect.top - gap, below = vh - rect.bottom - gap;
    var limit = Math.min(384, vw - 2 * gap, vh - 2 * gap);
    var beside = Math.max(left, right) >= Math.min(limit + gap, Math.max(above, below));
    var size = Math.min(limit, (beside ? Math.max(left, right) : Math.max(above, below)) - gap);
    if (size <= 0) return;

    var ratio = img.naturalWidth && img.naturalHeight ? img.naturalWidth / img.naturalHeight : 1;
    var width = Math.min(size, size * ratio), height = Math.min(size, size / ratio);
    var x = beside ? (right >= left ? rect.right + gap : rect.left - gap - width) : rect.left + (rect.width - width) / 2;
    var y = beside ? rect.top + (rect.height - height) / 2 : (below >= above ? rect.bottom + gap : rect.top - gap - height);
    stickerPreview = document.createElement('img');
    stickerPreview.className = 'nichan-sticker-preview';
    stickerPreview.alt = '';
    stickerPreview.src = original;
    stickerPreview.style.width = width + 'px';
    stickerPreview.style.height = height + 'px';
    stickerPreview.style.left = Math.max(gap, Math.min(x, vw - width - gap)) + 'px';
    stickerPreview.style.top = Math.max(gap, Math.min(y, vh - height - gap)) + 'px';
    document.body.appendChild(stickerPreview);
  }

  var disable_all = function(keep_files) {
    if (picker) {
      hideStickerPreview();
      picker.hidden = true;
      $(picker).find('input:checked').prop('checked', false);
      $('#upload_selection [data-nichan-stickers]').attr('aria-expanded', 'false');
    }
    $("#upload").hide();
    $("[id^=upload_file]").hide();
    $(".file_separator").hide();
    $("#upload_url").hide();
    $("#upload_embed").hide();
    $(".add_image").hide();
    $(".dropzone-wrap").hide();
    var labels = $('#upload td > .file-spoiler');
    labels.hide().find('input').prop('disabled', true);

    if (!keep_files) {
      $('[id^=upload_file]').val('');
      labels.find('input').prop('checked', false);
    }
  };

  enable_file = function(keep_files) {
    disable_all(keep_files === true);
    $("#upload").show();
    $(".dropzone-wrap").show();
    $(".file_separator").show();
    $("[id^=upload_file]").show();
    $(".add_image").show();
    if ($('#upload_file').length) $('#upload td > .file-spoiler').show().find('input').prop('disabled', false);
  };

  enable_url = function() {
    disable_all();
    $("#upload").show();
    $("#upload_url").show();
    $('#upload td > .file-spoiler').first().show().find('input').prop('disabled', false);

    $('label[for="file_url"]').html(_("URL"));
  };

  enable_embed = function() {
    disable_all();
    $("#upload_embed").show();
  };

  function openStickers(button) {
    if (!picker.hidden) { enable_file(); return; }
    disable_all();
    var form = picker.closest('form');
    if (form.nichanClearFiles) form.nichanClearFiles();
    $(form).find('[name^=file_url]').val('');
    if (!picker.childElementCount) {
      var catalog = JSON.parse(picker.dataset.catalog);
      var revision = picker.dataset.revision ? '?v=' + picker.dataset.revision : '';
      Object.keys(catalog).forEach(function (filename) {
        var original = picker.dataset.base + filename + revision;
        var title = catalog[filename];
        if (en && /[\u0400-\u04ff]/.test(title)) {
          title = filename.replace(/^sticker-\d+-|\.webp$/g, '').replace(/-/g, ' ');
        }
        var label = document.createElement('label');
        var radio = document.createElement('input');
        var img = document.createElement('img');
        label.addEventListener('pointerenter', function (event) {
          hideStickerPreview();
          if (event.pointerType !== 'touch') {
            previewTimer = setTimeout(function () { showStickerPreview(label, img, original); }, 500);
          }
        });
        label.addEventListener('pointerleave', hideStickerPreview);
        label.addEventListener('pointerdown', hideStickerPreview);
        radio.type = 'radio';
        radio.name = 'nichan_sticker';
        radio.value = filename;
        radio.setAttribute('aria-label', title);
        img.alt = '';
        img.loading = 'lazy';
        img.decoding = 'async';
        img.src = revision ? picker.dataset.base + 'picker/' + filename + revision : original;
        label.append(radio, img);
        picker.appendChild(label);
      });
    }
    picker.hidden = false;
    $('#upload td > .file-spoiler').first().show().find('input').prop('disabled', false);
    button.setAttribute('aria-expanded', 'true');
    $("#upload").show();
    picker.querySelector('input').focus();
  }

  if (enabled_url || enabled_embed || can_draw || picker) {
    var en = window.nichan_lang === "en"; // (English on /int/)
    $("<tr><th>"+window.nichanI18n.labels['Select']+"</th><td id='upload_selection'></td></tr>").insertBefore("#upload");
    var my_html = "<a href='javascript:void(0)' onclick='enable_file(); return false;'>"+window.nichanI18n.labels['File']+"</a>";
    if (enabled_url) {
      my_html += " / <a href='javascript:void(0)' onclick='enable_url(); return false;'>"+_("Remote")+"</a>";
    }
    if (enabled_embed) {
      my_html += " / <a href='javascript:void(0)' onclick='enable_embed(); return false;'>"+_("Embed")+"</a>";
    }
    if (can_draw) {
      my_html += " / <a href='#' data-nichan-draw aria-haspopup='dialog'>" + window.nichanI18n.labels['Draw'] + "</a>";
    }
    if (picker) {
      document.addEventListener('scroll', hideStickerPreview, true);
      window.addEventListener('resize', hideStickerPreview);
      window.addEventListener('blur', hideStickerPreview);
      document.addEventListener('keydown', hideStickerPreview);
      picker.id = 'nichan-sticker-list';
      picker.setAttribute('role', 'radiogroup');
      picker.setAttribute('aria-label', window.nichanI18n.labels['Stickers']);
      my_html += " / <a href='#nichan-sticker-list' data-nichan-stickers aria-controls='nichan-sticker-list' aria-expanded='false'>" + window.nichanI18n.labels['Stickers'] + "</a>";
    }
    $("#upload_selection").html(my_html);
    $("#upload_selection [data-nichan-stickers]").on('click', function (event) {
      event.preventDefault();
      openStickers(this);
    });
    $(document).on('ajax_after_post', function () {
      $('#upload td > .file-spoiler input').prop('checked', false);
      if (picker && !picker.hidden) enable_file();
    });
    $("#upload_selection [data-nichan-draw]").on('click', function (event) {
      event.preventDefault();
      if (picker && !picker.hidden) enable_file();
      window.nichanOpenPaint(this);
    });

    enable_file();
  }
});
