/*
 * file-selector.js - Add support for drag and drop file selection, and paste from clipboard on supported browsers.
 *
 * Usage:
 *   $config['additional_javascript'][] = 'js/jquery.min.js';
 *   $config['additional_javascript'][] = 'js/ajax.js';
 *   $config['additional_javascript'][] = 'js/file-selector.js';
 */
function init_file_selector(max_images) {

$(document).ready(function () {
	// add options panel item
	if (window.Options && Options.get_tab('general')) {
		Options.extend_tab('general', '<label id="file-drag-drop"><input type="checkbox">' + _('Drag and drop file selection') + '</label>');

		$('#file-drag-drop>input').on('click', function() {
			if ($('#file-drag-drop>input').is(':checked')) {
				localStorage.file_dragdrop = 'true';
			} else {
				localStorage.file_dragdrop = 'false';
			}
		});

		if (typeof localStorage.file_dragdrop === 'undefined') localStorage.file_dragdrop = 'true';
		if (localStorage.file_dragdrop === 'true') $('#file-drag-drop>input').prop('checked', true);
	}
});

// disabled by user, incompatible browser, or already initialized.
if (localStorage.file_dragdrop == 'false' || !(window.URL.createObjectURL && window.File) || !$('#upload_file').length)
	return;

// multipost not enabled
if (typeof max_images == 'undefined') {
	var max_images = 1;
}

$('<div class="dropzone-wrap" style="display: none;">'+
	'<div class="dropzone" tabindex="0">'+
		'<div class="file-hint">'+window.nichanI18n.labels['Choose, drop or paste a file here']+'</div>'+
			'<div class="file-thumbs"></div>'+
		'</div>'+
	'</div>'+
'</div>').prependTo('#upload td');

var postForm = $('#upload').closest('form')[0];
if (!postForm) return;
var $thumbs = $(postForm).find('.file-thumbs');
var $spoiler = $('#upload_file').next('.file-spoiler');
$spoiler.hide().find('input').prop('disabled', true);
postForm.nichanAddFile = addFile;
postForm.nichanClearFiles = function () {
	$thumbs.children().each(function () { removeThumb($(this)); });
};
function removeThumb($row) {
	var url = $row.data('preview-url');
	if (url) URL.revokeObjectURL(url);
	$row.remove();
}
$('#upload_file').remove();  // remove the original file selector
$('.dropzone-wrap').css('user-select', 'none').show();  // let jquery add browser specific prefix

function addFile(file) {
	if (postForm.querySelector('.nichan-stickers:not([hidden])') || $thumbs.children().length >= max_images)
		return false;

	addThumb(file);
	return true;
}

function addThumb(file) {

	var fileName = (file.name.length < 24) ? file.name : file.name.substr(0, 22) + '…';
	var fileType = file.type.split('/')[0];
	var fileExt = file.name.split('.').pop().toLowerCase();
	var $container = $('<div>')
		.addClass('tmb-container')
		.data('file-ref', file)
		.append(
			$('<div>').addClass('remove-btn').html('✖'),
			$('<div>').addClass('file-tmb'),
			$('<div>').addClass('tmb-filename').text(fileName)
		)
		.appendTo($thumbs);

	var $fileThumb = $container.find('.file-tmb');
	if ($spoiler.length && (/^(image|video)$/.test(fileType) || /^(jpg|jpeg|png|gif|webp|bmp|mp4|webm)$/.test(fileExt))) {
		var $label = $spoiler.clone().css('display', '').insertAfter($fileThumb);
		$label.find('input').removeAttr('name').prop({disabled: false, checked: false});
	}
	if (fileType == 'image') {
		// if image file, generate thumbnail
		var objURL = window.URL.createObjectURL(file);
		$container.data('preview-url', objURL);
		$fileThumb.css('background-image', 'url('+ objURL +')');
	} else {
		var upload = document.getElementById('upload');
		var icons = $(upload).data('file-icons');
		if (icons) {
			var icon = Object.prototype.hasOwnProperty.call(icons, fileExt) ? icons[fileExt] : icons.default;
			$('<img>').attr({src: icon, alt: ''}).addClass('file-icon').appendTo($fileThumb);
		} else {
			$('<span>').text(fileExt.toUpperCase()).appendTo($fileThumb);
		}
	}
}

function appendFiles(formData) {
	if (formData.get('nichan_sticker')) return;
	$thumbs.children().each(function (i) {
		var key = i ? 'file' + (i + 1) : 'file';
		formData.append(key, $(this).data('file-ref'));
		if ($(this).find('.file-spoiler input').prop('checked')) formData.append('spoiler_files[]', key);
	});
}
if ('FormDataEvent' in window) {
	postForm.addEventListener('formdata', function (e) { appendFiles(e.formData); });
} else {
	$(document).on('ajax_before_post', function (e, data) { appendFiles(data); });
}

// clear file queue and UI on success
$(document).on('ajax_after_post', function () {
	postForm.nichanClearFiles();
});

var dragCounter = 0;
var dropHandlers = {
	dragenter: function (e) {
		e.stopPropagation();
		e.preventDefault();

		if (dragCounter === 0) $('.dropzone').addClass('dragover');
		dragCounter++;
	},
	dragover: function (e) {
		// needed for webkit to work
		e.stopPropagation();
		e.preventDefault();
	},
	dragleave: function (e) {
		e.stopPropagation();
		e.preventDefault();

		dragCounter--;
		if (dragCounter === 0) $('.dropzone').removeClass('dragover');
	},
	drop: function (e) {
		e.stopPropagation();
		e.preventDefault();

		$('.dropzone').removeClass('dragover');
		dragCounter = 0;
		if (document.querySelector('.paint-modal[open], .nichan-dm-overlay')) return;

		var fileList = e.originalEvent.dataTransfer.files;
		for (var i=0; i<fileList.length; i++) {
			addFile(fileList[i]);
		}
	}
};


// attach handlers
$(document).on(dropHandlers);

$(document).on('click', '.dropzone .remove-btn', function (e) {
	e.stopPropagation();

	removeThumb($(this).closest('.tmb-container'));
});

$(document).on('keypress click', '.dropzone', function (e) {
	e.stopPropagation();
	if ($(e.target).closest('.file-spoiler').length) return;

	// accept mouse click or Enter
	if ((e.which != 1 || e.target.className != 'file-hint') &&
		 e.which != 13)
		return;

	var $fileSelector = $('<input type="file" multiple>');

	$fileSelector.on('change', function (e) {
		if (this.files.length > 0) {
			for (var i=0; i<this.files.length; i++) {
				addFile(this.files[i]);
			}
		}
		$(this).remove();
	});

	$fileSelector.click();
});

$(document).on('paste', function (e) {
	if (document.querySelector('.paint-modal[open], .nichan-dm-overlay')) return;
	var clipboard = e.originalEvent.clipboardData;
	if (typeof clipboard.items != 'undefined' && clipboard.items.length != 0) {
		
		//Webkit
		for (var i=0; i<clipboard.items.length; i++) {
			if (clipboard.items[i].kind != 'file')
				continue;

			//convert blob to file
			var file = new File([clipboard.items[i].getAsFile()], 'ClipboardImage.png', {type: 'image/png'});
			addFile(file);
		}
	}
});

}
