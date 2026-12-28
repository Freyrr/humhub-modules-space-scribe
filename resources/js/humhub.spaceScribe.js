/**
 * Space Scribe: the choice and the order of the spaces to export, the
 * progress of an export that is running, and the notice before a PDF export
 * with text written from right to left.
 *
 * @license AGPL-3.0-or-later
 */
humhub.module('spaceScribe', function (module, require, $) {
    var timer = null;

    var initList = function (list) {
        var box = function (row) {
            return row.find('input[type=checkbox]');
        };
        // Too many for the page: the texts searched when all were selected,
        // and the spaces taken out again. The server finds the others.
        var selected = $('#space-scribe-selected');
        var except = $('#space-scribe-except');
        var texts = function () {
            return selected.val() ? JSON.parse(selected.val()) : [];
        };
        var leftOut = function () {
            return except.val() ? except.val().split(',') : [];
        };
        var leave = function (row, out) {
            var id = String(row.data('id'));
            except.val(leftOut().filter(function (other) {
                return other !== id;
            }).concat(out ? [id] : []).join(','));
        };
        var update = function () {
            var number = 0;
            var ids = [];
            list.children().each(function () {
                var row = $(this);
                var chosen = box(row).is(':checked') && !row.hasClass('of-all');
                row.toggleClass('chosen', chosen);
                row.find('.space-scribe-number').text(chosen ? (++number) + '.' : '');
                if (chosen) {
                    ids.push(row.data('id'));
                }
            });
            $('#space-scribe-chosen').val(ids.join(','));
            var searched = texts();
            var info = $('#space-scribe-selected-info').toggleClass('d-none', searched.length === 0);
            info.find('.space-scribe-searched').toggleClass('d-none', searched.indexOf('') !== -1).find('strong').text(searched.join(', '));
            info.find('.space-scribe-left').text(leftOut().length);
        };
        // The chosen ones stand on top, the last chosen at their end; the
        // others go back to the order of their names.
        var place = function (row) {
            var name = String(row.data('name'));
            row.detach();
            if (box(row).is(':checked')) {
                var last = list.children('.chosen').last();
                last.length ? last.after(row) : list.prepend(row);
                return;
            }
            var next = list.children().filter(function () {
                return !box($(this)).is(':checked') && String($(this).data('name')).localeCompare(name) > 0;
            }).first();
            next.length ? next.before(row) : list.append(row);
        };

        list.on('change', 'input[type=checkbox]', function () {
            var row = $(this).closest('li');
            var on = $(this).is(':checked');
            if (texts().length) {
                leave(row, !on);
            }
            if (row.data('all') && !row.hasClass('chosen')) {
                // It keeps its place in the order of the names.
                row.toggleClass('of-all', on);
            } else {
                place(row);
            }
            update();
        });
        list.on('click', '[data-move]', function () {
            var row = $(this).closest('li');
            if ($(this).data('move') === 'up') {
                row.prev('.chosen').before(row);
            } else {
                row.next('.chosen').after(row);
            }
            update();
            $(this).trigger('focus');
        });
        if ($.fn.sortable) {
            list.sortable({
                items: '> li.chosen',
                cancel: 'input, button',
                axis: 'y',
                update: update
            });
        }

        // The server has the other spaces: the page starts with a few.
        var url = list.data('url');
        var more = $('#space-scribe-more');
        var filter = $('#space-scribe-filter');
        var offset = Number(list.data('offset'));
        var request = 0;
        var typing = null;
        var text = function () {
            return filter.val().trim();
        };
        var show = function () {
            var part = text().toLowerCase();
            list.children('.chosen').each(function () {
                $(this).toggleClass('d-none', part !== '' && String($(this).data('name')).indexOf(part) === -1);
            });
        };
        /** Adds rows, or puts them in the place of those not chosen. */
        var load = function (all, replace) {
            var number = ++request;
            if (replace) {
                offset = 0;
            }
            return $.getJSON(url, {text: text(), offset: all ? 0 : offset, all: all ? 1 : 0, selected: selected.val()}).then(function (result) {
                if (number !== request) {
                    // Something else was typed meanwhile.
                    return $.Deferred().reject('old');
                }
                if (result.many) {
                    return result;
                }
                var rows = $('<ol>').append($.parseHTML(result.html)).children('li');
                if (replace) {
                    list.children(':not(.chosen)').remove();
                }
                offset += rows.length;
                var known = {};
                list.children().each(function () {
                    known[$(this).data('id')] = true;
                });
                list.append(rows.filter(function () {
                    return !known[$(this).data('id')];
                }));
                var out = leftOut();
                list.children('.of-all').each(function () {
                    if (out.indexOf(String($(this).data('id'))) !== -1) {
                        box($(this).removeClass('of-all')).prop('checked', false);
                    }
                });
                more.toggleClass('d-none', !result.more);
                show();
                return result;
            }, function (xhr) {
                module.log.error(xhr, true);
                return $.Deferred().reject('failed');
            });
        };
        more.on('click', function () {
            load(false, false);
        });
        filter.on('input', function () {
            clearTimeout(typing);
            typing = setTimeout(function () {
                load(false, true);
            }, 250);
        }).on('keydown', function (event) {
            // Enter looks for a space, it does not start the export.
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });
        // All that match the filter, also those not shown yet.
        $('#space-scribe-all').on('click', function () {
            clearTimeout(typing);
            load(true, true).done(function (result) {
                if (result.many) {
                    selected.val(JSON.stringify(texts().concat(text()).filter(function (one, i, all) {
                        return all.indexOf(one) === i;
                    })));
                    except.val('');
                    load(false, true).always(update);
                    return;
                }
                list.children(':not(.chosen)').each(function () {
                    var row = $(this);
                    box(row).prop('checked', true);
                    leave(row, false);
                    row.addClass(row.data('all') ? 'of-all' : 'chosen');
                });
                update();
            });
        });
        $('#space-scribe-none').on('click', function () {
            list.children('.chosen').removeClass('chosen').each(function () {
                box($(this)).prop('checked', false);
            });
            selected.val('');
            except.val('');
            update();
            load(false, true);
        });
        update();
    };

    /**
     * A second click while the file is written would make the browser drop
     * the first request, and with it the file. So the form is sent once, until
     * the download starts, which a cookie tells, or another page is shown.
     */
    var COOKIE = 'space-scribe-download=';
    var waiting = null;

    var working = function (form, on) {
        form.dataset.scribeWorking = on ? '1' : '';
        $(form).find('[type=submit]').prop('disabled', on);
        $(form).find('#space-scribe-preparing').toggleClass('d-none', !on);
    };
    var free = function (form) {
        clearInterval(waiting);
        delete form.dataset.scribeSent;
        working(form, false);
    };
    var initOnce = function (form) {
        if (form.dataset.scribeOnce) {
            return;
        }
        form.dataset.scribeOnce = '1';
        // Firefox keeps a disabled button when a page is loaded again.
        free(form);
        // Before all other handlers.
        form.addEventListener('submit', function (event) {
            if (form.dataset.scribeSent) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }, true);
    };
    var sent = function (event) {
        var form = this;
        // Stopped by the validation, which sends the form itself afterwards.
        if (event.isDefaultPrevented()) {
            return;
        }
        if (form.dataset.scribeSent) {
            event.preventDefault();
            return;
        }
        form.dataset.scribeSent = '1';
        if ($(form).find('#space-scribe-preparing').length) {
            var token = Array.from(crypto.getRandomValues(new Uint8Array(16)), function (byte) {
                return byte.toString(16).padStart(2, '0');
            }).join('');
            $(form).find('[name=download]').remove();
            $('<input type="hidden" name="download">').val(token).appendTo(form);
            clearInterval(waiting);
            var end = Date.now() + 1200000;
            waiting = setInterval(function () {
                if (Date.now() > end || document.cookie.split('; ').some(function (cookie) {
                    return cookie.indexOf(COOKIE) === 0 && cookie.indexOf(token) > 0;
                })) {
                    free(form);
                }
            }, 500);
        }
        working(form, true);
    };
    $(document).on('submit', 'form[data-once]', sent);
    // Back from another page, which the browser kept as it was.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            $('form[data-once]').each(function () {
                free(this);
            });
        }
    });

    /**
     * Before a PDF export the server is asked for text the PDF cannot show
     * well. Whatever goes wrong here, the export starts as without it.
     */
    var initNotice = function (form) {
        var template = document.getElementById('space-scribe-right-to-left');
        if (!template || form.dataset.scribeNotice) {
            return;
        }
        form.dataset.scribeNotice = '1';
        var checked = false;
        var asking = false;
        // While others are searching: about 20 seconds in all.
        var tries = 0;

        var proceed = function () {
            checked = true;
            form.requestSubmit();
            checked = false;
        };
        var notice = function (names) {
            var node = template.content.firstElementChild.cloneNode(true);
            var modal = bootstrap.Modal.getOrCreateInstance(node);
            if (form.dataset.listSpaces && names.length) {
                $(node).find('.space-scribe-notice-spaces').removeClass('d-none').find('ul').append(names.map(function (name) {
                    return $('<li>').text(name);
                }));
            }
            var chosen = null;
            $(node).on('click', '[data-format]', function () {
                chosen = $(this).data('format');
                modal.hide();
            }).on('hidden.bs.modal', function () {
                modal.dispose();
                node.remove();
                if (chosen) {
                    $(form).find('input[type=radio][value=' + chosen + ']').prop('checked', true);
                    proceed();
                } else {
                    // Closed: back to the form, without the loader of the button.
                    require('ui.loader').reset($(form).find('[type=submit]'));
                }
            });
            document.body.appendChild(node);
            modal.show();
        };

        // Before the handlers of Yii, which would send the form.
        form.addEventListener('submit', function (event) {
            if (checked || $(form).find('input[type=radio][value=pdf]:checked').length === 0) {
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            if (asking) {
                return;
            }
            asking = true;
            tries = 0;
            working(form, true);
            ask();
        }, true);

        var ask = function () {
            $.ajax(form.dataset.check, {method: 'POST', data: $(form).serialize(), dataType: 'json', timeout: 40000}).always(function (result, status) {
                if (!document.body.contains(form)) {
                    return;
                }
                if (status === 'success' && result && result.busy && ++tries < 8) {
                    setTimeout(ask, 2500);
                    return;
                }
                asking = false;
                working(form, false);
                if (status === 'success' && result && result.found) {
                    try {
                        notice(result.spaces || []);
                        return;
                    } catch (e) {
                        module.log.error(e);
                    }
                }
                proceed();
            });
        };
    };

    /** Only the exports are loaded again: the form keeps what was chosen. */
    var watch = function () {
        clearTimeout(timer);
        if (!$('#space-scribe-exports[data-running]').length) {
            return;
        }
        timer = setTimeout(function () {
            $.get($('#space-scribe-exports').data('url')).done(function (html) {
                var fresh = $('<div>').append($.parseHTML(html)).find('#space-scribe-exports');
                // Not under an open question about one of them.
                if (fresh.length && !$('.modal.show').length) {
                    $('#space-scribe-exports').replaceWith(fresh);
                    if (!fresh.is('[data-running]')) {
                        // Told once, when it has ended.
                        $('#space-scribe-status').text(fresh.find('.space-scribe-export-text').first().text().replace(/\s+/g, ' ').trim());
                    }
                }
            }).always(watch);
        }, 4000);
    };

    var init = function () {
        $('#space-scribe-list').each(function () {
            initList($(this));
        });
        $('form[data-once]').each(function () {
            initOnce(this);
        });
        $('form[data-check]').each(function () {
            initNotice(this);
        });
        watch();
    };

    /** Changes not saved are given up too: HumHub must not ask about them after its question. */
    var reset = function (event) {
        event.$trigger.closest('form').data('state', null);
        require('client').post(event).catch(function (error) {
            module.log.error(error, true);
        });
    };

    module.export({
        init: init,
        reset: reset,
        initOnPjaxLoad: true,
        unload: function () {
            clearTimeout(timer);
            clearInterval(waiting);
        }
    });
});
