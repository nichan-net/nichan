/*
 * multi-image.js - Add support for multiple images to the post form
 *
 * Copyright (c) 2014 Fredrick Brennan <admin@8chan.co>
 *
 * Usage:
 *   $config['max_images'] = 3;
 *   $config['additional_javascript'][] = 'js/jquery.min.js';
 *   $config['additional_javascript'][] = 'js/multi-image.js';
 */

function nichanNextFileInput(form) {
    var inputs = form.querySelectorAll('#upload input[type=file]');
    if (!inputs.length || inputs.length >= max_images) return null;
    var last = inputs[inputs.length - 1];
    var label = $(last).next('.file-spoiler');
    var input = document.createElement('input');
    input.type = 'file';
    input.name = 'file' + (inputs.length + 1);
    input.id = 'upload_' + input.name;
    (label[0] || last).after($('<br class="file_separator">')[0], input);
    if (label.length) label.clone().insertAfter(input).find('input').val(input.name).prop('checked', false);
    return input;
}

function multi_image() {
    $('#upload_file').each(function () {
        var label = $(this).next('.file-spoiler');
        $(label[0] || this).after('<a href="#" class="add_image">+</a>');
    });
    $(document).on('click', 'a.add_image', function(e) {
        e.preventDefault();
        nichanNextFileInput(this.closest('form'));
    });
}

if (active_page == 'thread' || active_page == 'index' && max_images > 1) {
	$(document).ready(multi_image);
}
