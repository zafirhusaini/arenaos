document.addEventListener('DOMContentLoaded', () => {
    window.lucide?.createIcons();
    document.querySelectorAll('form[method="post"]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.getAttribute('aria-busy') === 'true' ||
                (form.dataset.confirm && !window.confirm(form.dataset.confirm))) {
                event.preventDefault();
                return;
            }
            form.setAttribute('aria-busy', 'true');
        });
    });
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('form[aria-busy]').forEach(form => form.removeAttribute('aria-busy'));
    });
    document.querySelectorAll('[data-print]').forEach(button => {
        button.addEventListener('click', () => window.print());
    });
    document.querySelectorAll('form select[name="period"]').forEach(period => {
        period.form.querySelectorAll('input[type="date"]').forEach(input => {
            input.addEventListener('change', () => { period.value = 'custom'; });
        });
    });
    document.querySelectorAll('[data-court-list]').forEach(courts => {
        const sport = courts.form.elements.sport;
        const feedback = courts.parentElement.querySelector('[data-court-feedback]');
        let request;
        const refresh = async () => {
            request?.abort();
            request = new AbortController();
            const selected = courts.value || courts.dataset.selected;
            const previousSport = sport.value;
            courts.disabled = true;
            feedback.textContent = 'Loading facilities…';
            try {
                const query = new URLSearchParams({sport: sport.value});
                const response = await fetch(courts.dataset.courtList + '?' + query, {signal: request.signal});
                if (!response.ok) throw new Error();
                const result = await response.json();
                if (sport.value !== previousSport) return;
                courts.replaceChildren(new Option('Find the best court for me', ''));
                for (const facility of result.data) {
                    courts.add(new Option(facility.facility_name, facility.facility_id, false,
                        String(facility.facility_id) === selected));
                }
                courts.dataset.selected = '';
                courts.disabled = false;
                feedback.textContent = result.data.length ? '' : 'No active facilities for this sport.';
            } catch (error) {
                if (error.name !== 'AbortError') {
                    courts.replaceChildren(new Option('Find the best court for me', ''));
                    courts.disabled = false;
                    feedback.textContent = 'Court preferences unavailable. You can still search.';
                }
            }
        };
        sport.addEventListener('change', refresh);
        refresh();
    });
    const alerts = document.querySelector('[data-notifications]');
    if (alerts) {
        const refresh = async () => {
            try {
                const response = await fetch(alerts.dataset.notifications, {credentials: 'same-origin'});
                const result = await response.json();
                if (result.ok) {
                    alerts.querySelector('[data-unread]').textContent = result.data.unread || '';
                    alerts.setAttribute('aria-label', result.data.unread + ' unread notifications');
                }
            } catch {
                // The notification centre remains available through the link.
            }
        };
        refresh();
        window.addEventListener('focus', refresh);
    }
    if (!window.Chart) return;
    const currency = new Intl.NumberFormat('en-MY', {style:'currency', currency:'MYR', currencyDisplay:'narrowSymbol'});
    const numbers = new Intl.NumberFormat('en-MY', {maximumFractionDigits:2});
    const statusColors = {successful:'#36754B',in_progress:'#B7791F',other:'#64748B',confirmed:'#36754B',completed:'#148579',cancelled:'#B94A48',expired:'#64748B',pending_payment:'#B7791F',forming:'#3569A8',at_risk:'#C46A25',recovered:'#36754B',failed:'#B94A48',financial_offer:'#B7791F',player_search:'#3569A8'};
    document.querySelectorAll('canvas[data-series]').forEach(canvas => {
        const {labels, values, name, options: config = {}} = JSON.parse(canvas.dataset.series);
        const type = canvas.dataset.type || 'bar', donut = type === 'doughnut' || type === 'pie', horizontal = !!config.horizontal;
        const unit = config.unit || (name.includes('RM') ? 'RM' : name.includes('%') ? '%' : '');
        const format = value => unit === 'RM' ? currency.format(value) : numbers.format(value) + (unit === '%' ? '%' : '');
        const displayLabels = config.month ? labels.map(value => {
            const match = /^(\d{4})-(\d{2})$/.exec(value);
            return match ? new Intl.DateTimeFormat('en-MY',{month:'short',year:'2-digit',timeZone:'UTC'}).format(new Date(value+'-01T00:00:00Z')) : value;
        }) : labels;
        const palette = ['#3569A8','#148579','#7862A3','#B7791F','#B94A48','#64748B','#36754B'];
        const color = config.color || '#36754B';
        const background = config.semantic ? labels.map((_,i)=>statusColors[config.statusKeys[i]] || '#64748B') : donut ? labels.map((_,i)=>palette[i%palette.length]) : color;
        const valueAxis = {beginAtZero:true, ticks:{precision:unit==='count'?0:undefined,callback:format,font:{size:11}},grid:{color:'#E7ECE8'}};
        const categoryAxis = {ticks:{autoSkip:!horizontal,maxRotation:0,font:{size:11}},grid:{display:false}};
        new Chart(canvas, {
            type,
            data:{labels:displayLabels,datasets:[{label:name,data:values,borderColor:donut?'#fff':color,backgroundColor:background,borderWidth:donut?2: type==='line'?2:0,borderRadius:4,tension:0,pointRadius:type==='line'?2:0}]},
            options:{indexAxis:horizontal?'y':'x',animation:matchMedia('(prefers-reduced-motion: reduce)').matches?false:{},responsive:true,maintainAspectRatio:false,
                scales:donut?{}:horizontal?{x:valueAxis,y:categoryAxis}:{x:categoryAxis,y:valueAxis},
                plugins:{legend:{display:donut,position:'bottom',labels:{usePointStyle:true,boxWidth:8,font:{size:11}}},
                    tooltip:{callbacks:{label:item=>item.label+' · '+format(item.raw)+(donut&&values.reduce((a,b)=>a+Number(b),0)>0?' ('+numbers.format(100*Number(item.raw)/values.reduce((a,b)=>a+Number(b),0))+'%)':'')}}}}
        });
    });
});

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('img[data-fallback]').forEach(img => {
        const fallback = () => { if (img.getAttribute('src') !== img.dataset.fallback) img.src = img.dataset.fallback; };
        img.addEventListener('error', fallback);
        if (img.complete && !img.naturalWidth) fallback();
    });
    const hero = document.querySelector('[data-carousel]');
    if (hero) {
        const slides = [...hero.querySelectorAll('.slide')], dots = [...hero.querySelectorAll('.dot')];
        const play = hero.querySelector('[data-play]'), motion = matchMedia('(prefers-reduced-motion: reduce)');
        let index = 0, timer, playing = !motion.matches;
        const show = value => {
            index = value;
            slides.forEach((slide,i) => slide.classList.toggle('current', i === index));
            dots.forEach((dot,i) => dot.setAttribute('aria-pressed', String(i === index)));
        };
        const update = () => {
            clearInterval(timer);
            if (playing && !document.hidden) timer = setInterval(() => show((index + 1) % slides.length), 3000);
            if (play) play.textContent = playing ? 'Pause' : 'Play';
        };
        dots.forEach((dot,i) => dot.addEventListener('click', () => { show(i); if (!play) playing = false; update(); }));
        play?.addEventListener('click', () => { playing = !playing; update(); });
        motion.addEventListener('change', () => { playing = !motion.matches; update(); });
        document.addEventListener('visibilitychange',update); update();
    }
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-dialog]');
        if (!button) return;
        const dialog = document.getElementById(button.dataset.dialog);
        if (dialog && !dialog.open) {
            const parent = button.closest('dialog[open]');
            if (parent && parent !== dialog) parent.close();
            dialog.showModal();
        }
    });
    document.querySelectorAll('dialog[data-open]').forEach(dialog => dialog.showModal());
    document.querySelectorAll('select[name="period"]').forEach(select => {
        const toggle = () => select.form.querySelectorAll('input[type=date]').forEach(input => {input.closest('label').hidden = select.value !== 'custom';});
        select.addEventListener('change',toggle); toggle();
    });
});

// Keep the server review separate from any changed search criteria.
document.addEventListener('DOMContentLoaded', () => {
    const booking = document.querySelector('[data-booking]');
    if (booking) {
        const {sport, type, format, start, end, spots} = booking.elements;
        const sports = JSON.parse(booking.dataset.formats);
        const sync = () => {
            const shared = type.value === 'community';
            booking.querySelector('[data-shared-help]').hidden = !shared;
            booking.querySelector('[data-community-window]').hidden = !shared;
            booking.querySelector('[data-private-window]').hidden = shared;
            format.closest('label').hidden = !shared;
            format.required = shared;
            format.disabled = !shared;
            for (const option of format.options) {
                option.hidden = option.disabled = !!option.value && String(sports[option.value]) !== sport.value;
            }
            if (format.selectedOptions[0]?.disabled) format.value = '';
            end.setCustomValidity(end.value && start.value && end.value <= start.value
                ? 'End time must be later on the same day.' : '');
            spots.setAttribute('aria-label', shared ? 'Your player and guest spots' : 'Players in your private group');
        };
        const cards = [...document.querySelectorAll('[data-booking-sport]')];
        const highlight = () => cards.forEach(card => card.setAttribute('aria-pressed', String(card.dataset.bookingSport === sport.value)));
        cards.forEach(card => card.addEventListener('click', () => {
            if (sport.value !== card.dataset.bookingSport) {
                sport.value = card.dataset.bookingSport;
                sport.dispatchEvent(new Event('input', {bubbles:true}));
                sport.dispatchEvent(new Event('change', {bubbles:true}));
            }
            booking.elements.date.focus({preventScroll:true});
        }));
        sport.addEventListener('change', highlight);
        highlight();
        const duration = booking.querySelector('[data-duration]');
        if (duration) {
            const durationField = booking.querySelector('[data-duration-field]');
            const endField = end.closest('label');
            const preview = booking.querySelector('[data-end-preview]');
            const minutes = value => { const [h,m] = value.split(':').map(Number); return h*60+m; };
            const difference = minutes(end.value)-minutes(start.value);
            duration.value = [...duration.options].some(o => o.value === String(difference)) ? String(difference) : 'custom';
            durationField.hidden = false;
            const updateDuration = () => {
                const custom = duration.value === 'custom';
                endField.hidden = !custom;
                start.setCustomValidity('');
                if (!custom && start.value) {
                    const finish = minutes(start.value)+Number(duration.value);
                    if (finish >= 1440) {
                        end.value = '';
                        start.setCustomValidity('Choose an earlier start time or shorter duration.');
                    } else {
                        end.value = String(Math.floor(finish/60)).padStart(2,'0')+':'+String(finish%60).padStart(2,'0');
                    }
                }
                preview.textContent = end.value ? 'Ends at '+end.value+' MYT' : 'Choose a session ending on the same day.';
                sync();
            };
            duration.addEventListener('change', updateDuration);
            start.addEventListener('input', updateDuration);
            end.addEventListener('input', updateDuration);
            updateDuration();
        }
        const date = booking.elements.date;
        const updateWindow = () => {
            const today = new Date(date.min+'T12:00:00Z');
            today.setUTCDate(today.getUTCDate()+(type.value==='community'?3:14));
            date.max = today.toISOString().slice(0,10);
        };
        type.addEventListener('change', updateWindow);
        updateWindow();
        booking.addEventListener('input', sync);
        sync();
    }
    const offers = document.querySelector('#offers');
    if (offers && !document.querySelector('.message [role=alert]')) offers.focus({preventScroll:true});
    document.querySelectorAll('form[method=get]').forEach(form => {
        form.addEventListener('input', () => {
            const review = document.querySelector('#offers, form:has([name="action"][value="confirm"]), form:has([name="action"][value="cancel"])');
            if (review && !review.hidden) {
                review.hidden = true;
                const note = document.createElement('p');
                note.setAttribute('role', 'status');
                note.textContent = 'Your selection changed. Submit the form again to review the updated terms.';
                form.after(note);
            }
        });
    });
    document.querySelectorAll('input[name=report]').forEach(choice => choice.addEventListener('change', () => {
        const {column, sort} = choice.form.elements;
        column.disabled = sort.disabled = true;
        column.closest('label').hidden = sort.closest('label').hidden = true;
    }));
    document.querySelectorAll('form').forEach((form, index) => {
        const match = form.elements.confirm_password;
        if (match) {
            form.addEventListener('input', () => {
                match.setCustomValidity(match.value && match.value !== form.elements.password.value ? 'Passwords must match.' : '');
            });
        }
        const validate = field => {
            if (!field.closest('.field')) return;
            const id = 'feedback-' + index + '-' + field.name;
            let note = document.getElementById(field.getAttribute('aria-describedby') || id);
            if (field.validity.valid) {
                field.removeAttribute('aria-invalid');
                field.removeAttribute('aria-describedby');
                note?.remove();
                return;
            }
            if (!note) {
                note = document.createElement('small');
                note.id = id;
                note.className = 'field-error';
                field.parentElement.append(note);
            }
            note.id = id;
            note.textContent = field.validationMessage;
            field.setAttribute('aria-invalid','true');
            field.setAttribute('aria-describedby', id);
        };
        form.addEventListener('invalid', event => validate(event.target), true);
        form.addEventListener('input', () => form.querySelectorAll('[aria-invalid]').forEach(validate));
        form.addEventListener('submit', () => {
            if (form.getAttribute('aria-busy') === 'true') {
                const feedback = document.createElement('span');
                feedback.className = 'busy-note';
                feedback.setAttribute('role','status');
                feedback.textContent = 'Processing…';
                form.append(feedback);
            }
        });
    });
    window.addEventListener('pageshow', () => document.querySelectorAll('.busy-note').forEach(note => note.remove()));
    document.querySelectorAll('.message [role=alert]').forEach(message => {
        message.tabIndex = -1;
        message.focus();
    });
});

document.addEventListener('DOMContentLoaded', () => {
    const toggle = document.querySelector('.shell-toggle-open');
    const closeToggle = document.querySelector('.shell-toggle-close');
    if (!toggle) return;
    const nav = document.getElementById('admin-navigation');
    const desktop = matchMedia('(min-width: 992px)');
    let compact = false;
    try { compact = localStorage.getItem('arena-admin-sidebar') === 'closed'; } catch {}
    const display = expanded => {
        nav.hidden = !expanded;
        document.body.classList.toggle('sidebar-closed', !expanded);
        toggle.setAttribute('aria-expanded', String(expanded));
        toggle.hidden = expanded;
        if (closeToggle) {
            closeToggle.hidden = !expanded;
            closeToggle.setAttribute('aria-expanded', String(expanded));
        }
    };
    const reset = () => display(desktop.matches && !compact);
    reset();
    const changeSidebar = () => {
        display(nav.hidden);
        if (desktop.matches) {
            compact = nav.hidden;
            try { localStorage.setItem('arena-admin-sidebar', compact ? 'closed' : 'open'); } catch {}
        }
        (nav.hidden ? toggle : closeToggle)?.focus();
    };
    toggle.addEventListener('click', changeSidebar);
    closeToggle?.addEventListener('click', changeSidebar);
    desktop.addEventListener('change', reset);
    document.addEventListener('click', event => {
        if (!desktop.matches && !nav.hidden && !nav.contains(event.target) && !toggle.contains(event.target)) display(false);
        document.querySelectorAll('.record-actions[open]').forEach(menu => {
            if (!menu.contains(event.target)) menu.open = false;
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const menu = event.target.closest('.record-actions[open]');
        if (menu) { menu.open = false; menu.querySelector('summary').focus(); }
        else if (!desktop.matches && !nav.hidden) { display(false); toggle.focus(); }
    });
});

document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('.overview-period');
    const period = form?.querySelector('[name="overview_period"]');
    if (!period) return;
    const sync = () => {
        form.querySelectorAll('[data-overview-period]').forEach(group => {
            const active = group.dataset.overviewPeriod === period.value;
            group.hidden = !active;
            group.querySelectorAll('input').forEach(input => { input.disabled = !active; input.required = active; });
        });
    };
    period.addEventListener('change', sync);
    sync();
});

document.addEventListener('DOMContentLoaded', () => {
    const region = document.getElementById('booking-results');
    if (!region) return;
    const sync = () => {
        const sport = region.querySelector('[name="sport_id"]');
        const court = region.querySelector('[name="facility_id"]');
        if (!sport || !court) return;
        for (const option of court.options) {
            const allowed = !option.value || !sport.value || option.dataset.sport === sport.value;
            option.hidden = !allowed;
            option.disabled = !allowed;
        }
        if (court.selectedOptions[0]?.disabled) court.value = '';
    };
    let pending;
    const load = async (url, push = true) => {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        region.setAttribute('aria-busy','true');
        try {
            const response = await fetch(url, {signal:controller.signal, credentials:'same-origin'});
            if (!response.ok) throw new Error('Request failed');
            const doc = new DOMParser().parseFromString(await response.text(),'text/html');
            const next = doc.getElementById('booking-results');
            if (!next) throw new Error('Missing results');
            region.innerHTML = next.innerHTML;
            if (push) history.pushState(null,'',url);
            sync();
            window.lucide?.createIcons();
        } catch (error) {
            if (error.name !== 'AbortError') {
                const note = document.createElement('p');
                note.setAttribute('role','alert');
                note.textContent = 'Unable to update bookings. Please try again.';
                region.prepend(note);
            }
        } finally {
            if (pending === controller) region.removeAttribute('aria-busy');
        }
    };
    region.addEventListener('change', event => { if (event.target.name === 'sport_id') sync(); });
    region.addEventListener('submit', event => {
        if (event.target.id !== 'booking-filters') return;
        event.preventDefault();
        const url = new URL(location.href);
        url.search = new URLSearchParams(new FormData(event.target)).toString();
        url.searchParams.set('page','admin-bookings');
        load(url);
    });
    region.addEventListener('click', event => {
        const link = event.target.closest('a.admin-filter-reset, a.column-sort, .pager a');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        load(link.href);
    });
    window.addEventListener('popstate', () => load(location.href,false));
    sync();
});

/* Progressive enhancement: retain the original validated HH:MM input without JS. */
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('input[data-time-wheel]').forEach(input => {
        const field = input.closest('label');
        const wrapper = document.createElement('div');
        wrapper.className = 'admin-time-wheel';
        const parts = input.value.split(':');
        const selects = ['Hour','Minute'].map((label,index) => {
            const select = document.createElement('select');
            select.size = 3;
            select.required = input.required;
            select.setAttribute('aria-label', field.querySelector('span').textContent.trim() + ' — ' + label);
            const blank = new Option(label,'');
            blank.disabled = true;
            select.add(blank);
            for (let n=0;n<(index===0?24:60);n++) {
                const value = String(n).padStart(2,'0');
                select.add(new Option(value,value));
            }
            select.value = parts[index] || '';
            select.addEventListener('wheel', event => {
                if (document.activeElement !== select) return;
                event.preventDefault();
                select.selectedIndex = Math.max(1,Math.min(select.options.length-1,select.selectedIndex + (event.deltaY>0?1:-1)));
                select.options[select.selectedIndex].scrollIntoView({block:'nearest'});
                sync();
            },{passive:false});
            select.addEventListener('change', () => sync());
            return select;
        });
        const sync = () => {
            input.value = selects.every(select=>select.value!=='') ? selects.map(select=>select.value).join(':') : '';
        };
        const colon = document.createElement('span');
        colon.textContent = ':';
        colon.setAttribute('aria-hidden','true');
        wrapper.append(selects[0],colon,selects[1]);
        input.after(wrapper);
        input.type = 'hidden';
        input.required = false;
        sync();
    });
});

document.addEventListener('DOMContentLoaded', () => {
    const countdown = document.querySelector('[data-danger-countdown]');
    if (!countdown) return;
    const deadline = Date.now() + Number(countdown.dataset.dangerCountdown) * 1000;
    const update = () => {
        const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        countdown.textContent = String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0');
        if (!seconds) {
            document.querySelectorAll('.danger-confirm[open]').forEach(dialog => dialog.close());
            window.location.reload();
        }
    };
    update();
    window.setInterval(update, 1000);
    window.addEventListener('pageshow', update);
});

/* Keep the viewport stable when refining court searches or community filters. */
document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('.booking-search');
    if (!form) return;
    const key = 'arenaos:booking-scroll';
    const page = form.querySelector('[name="page"]')?.value;
    if (!['book','community'].includes(page)) return;
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        sessionStorage.removeItem(key);
        if (saved && saved.page === page && Date.now()-saved.time < 15000) {
            const restore = () => window.scrollTo(0,saved.y);
            requestAnimationFrame(restore);
            if (document.readyState !== 'complete') window.addEventListener('load',restore,{once:true});
        }
    } catch (_) {}
    const remember = () => {
        try { sessionStorage.setItem(key,JSON.stringify({page,y:window.scrollY,time:Date.now()})); } catch (_) {}
    };
    form.addEventListener('submit',remember);
    if (page === 'community') {
        document.querySelectorAll('.game-sport, .content .actions .back-link').forEach(link => {
            link.addEventListener('click',event => {
                if (!event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button===0) remember();
            });
        });
    }
});
