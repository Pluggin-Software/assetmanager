

$(document).ready(function () {

    // asset search
    $(document).on('click','.activatebutton',function () {

        //refresh the list
        let textbox = $(this).closest('.searchbox').find('.searchbox_text');

        //submit it
        html_element_post($(textbox));
    })

    // asset search
    $(document).on('click','.searchbox_pagination',function () {

        //refresh the list
        let textbox = $(this).closest('.searchbox').find('.searchbox_text');

        // update the searchbox start and limit params
        $(textbox).data('start',$(this).data('start'));
        $(textbox).data('limit',$(this).data('limit'));
        // now the dom
        $(textbox).attr('data-start',$(this).data('start'));
        $(textbox).attr('data-limit',$(this).data('limit'));

        //submit it
        html_element_post($(textbox));
    })

    // asset search
    $(document).on('click','.tab',function () {

        //refresh the list
        let textbox = $("#"+$(this).data('tabfor')).find('.searchbox_text');

        //submit it
        html_element_post($(textbox));
    })


    //field creation form
    $(document).on('change', '#Bluesheets_id', function () {

        let classmethod = $('#Bluesheets_id option:selected').val();

        //get form from backend
        $.ajax({
            url: '/',
            type: "POST",
            data: {
                'action':'ajax',
                'useclass':'estuaries_modules\\AssetManager',
                'usemethod':'ajax_bluesheet_id_selected',
                'Bluesheets_id':classmethod
            },
            cache: false
        }).done(function (html) {

            const bls = JSON.parse(html)
            console.log(bls)
            if(bls.title) {
                    $('#title').val(bls.title);
            }
            if(bls.description) {
                    $('#description').val(bls.description);
                    // Summernote replaced TinyMCE; tinyMCE.activeEditor threw
                    // here, so the date and account below never filled in.
                    if ($('#description').next('.note-editor').length) {
                        $('#description').summernote('code', bls.description);
                    }
            }
            if(bls.date_ordered) {
                $('#date_ordered').val(bls.date_ordered);
                console.log(bls.date_ordered)
                es_load('flatpickr').then(function () {
                    $('#flatpicker_date_ordered').flatpickr().setDate(bls.date_ordered);
                });
            }
            if(bls.mdsg_accounts_id) {
                $('#mdsg_accounts_id option:eq('+bls.mdsg_accounts_id+')').prop('selected', true)
                es_load('select2').then(function () {
                    var dyn_selectbox = $("#mdsg_accounts_id").select2();
                    dyn_selectbox.val(bls.mdsg_accounts_id).trigger("change");
                });
            }
        });
    });

    //field creation form
    $(document).on('change', '#field_type_drop', function () {

        let classmethod = $('#field_type_drop option:selected').val();

        console.log($('#form_builder_form').length);

        //get form from backend
        $.ajax({
            url: location.href,
            type: "POST",
            data: {
                'action':'ajax',
                'useclass':'estuaries_modules\\AssetManager',
                'usemethod':'ajax_field_form_selected',
                'form_type':classmethod
            },
            cache: false
        }).done(function (html) {
            //console.log(html)
            $('#formbox').html(html);
        });

    })

    // A field created in the stacked modal is added to the section by
    // am_after_field_created(), which the save's reply runs. This used to run
    // on submit, before the save, behind a setTimeout(null, 1000) that waited
    // for nothing.
    // capture ajax_posts and prevent default
    $(document).on('submit','.ajax_post', function () {


        alert('got it')
        //set_reservation($(this));
    })


    // form builder form
    $(document).on('change', '#asset_type_fields', function () {

        let asset_field_id = $('#asset_type_fields option:selected').val();

        if(asset_field_id>'' && asset_field_id !== '_') {

            // they want to build a field for the form—open the form builder modal
            if(asset_field_id==='_create_field_') {

                // get the asset_types_id
                let asset_types_id = $(this).closest('form').find('input[name=asset_types_id]').val();
                // a second standard modal, stacked on the section's (1.11.0):
                // the legacy one had its own plain "X" and no stacking
                am_open_stacked_modal({ 'usemethod': 'ajax_field_form', 'asset_types_id': asset_types_id });

            } else {

                //get form from backend
                $.ajax({
                    url: location.href,
                    type: "POST",
                    data: {
                        'action':'ajax',
                        'useclass':'estuaries_modules\\AssetManager',
                        'usemethod':'ajax_form_builder_add_field',
                        'asset_field_id':asset_field_id
                    },
                    cache: false
                }).done(function (html) {
                    //console.log(html)
                    $('#formfields').append(html);
                    refresh_selectbox();

                });
            }
        }
        $('#asset_type_fields').prop("selectedIndex",0);
    })

});

function refresh_selectbox() {

    let exceptthese = [];
    $('#formfields').find('input').each(function () {
        exceptthese.push($(this).val());
    })

    // update selectbox
    ajaxPost('estuaries_modules\\AssetManager', 'ajax_get_form_group_selectbox', {exceptfields:exceptthese}, '#field_select', null)
}

function refresh_list() {


    // give the server a moment to do the above task
    setTimeout(null, 1000);

    // add new field to form group
    ajaxPost('estuaries_modules\\AssetManager', 'ajax_form_builder_add_newly_created_field', {}, '#formfields', null, 1);
}

/**
 * Open a standard modal (modal.js) ON TOP of the one already open, and load
 * this module's handler into it. The section modal stays open beneath.
 */
function am_open_stacked_modal(data) {
    const level = es_modal_push(false);
    const target = es_modal_content_selector(level);

    $(target).html('<p class="am-builder-note">Loading…</p>');

    $.ajax({
        url: location.href,
        type: 'POST',
        data: $.extend({ action: 'ajax', useclass: 'estuaries_modules\\AssetManager' }, data),
        cache: false
    }).done(function (html) {
        $(target).html(html);
    }).fail(function () {
        $(target).html('<p class="am-builder-note">That did not load. Close this and try again.</p>');
    });
}

/**
 * Run by the reply to "Create field": the field exists now, so add it to the
 * section being edited and drop it from the picker.
 */
function am_after_field_created() {
    refresh_list();
    refresh_selectbox();
}

/*
 * Keep an open .am-menu on the screen. A menu hangs from the side of its
 * button its class names (.am-menu-right: the right edge), which is right
 * where the button sits at the end of a row; on a phone the row wraps and the
 * button lands at the left, so a right-hung menu opened off the screen
 * (asset/21's ⋯ at x = -123, Edit and Duplicate unreachable). On opening,
 * measure it and hang it from whichever side keeps it in view. `toggle` does
 * not bubble, hence the capture phase.
 */
document.addEventListener('toggle', function (e) {
    var menu = e.target;
    if (!menu.classList || !menu.classList.contains('am-menu') || !menu.open) return;
    var list = menu.querySelector('.am-menu-list');
    if (!list) return;

    list.classList.remove('am-menu-flip-left', 'am-menu-flip-right');
    var gutter = 8;
    var box = list.getBoundingClientRect();
    if (box.left < gutter) list.classList.add('am-menu-flip-left');
    else if (box.right > window.innerWidth - gutter) list.classList.add('am-menu-flip-right');
}, true);
