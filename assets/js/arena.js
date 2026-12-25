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
    const alerts = document.querySelector('[data-notifications]');
    if (alerts) {
        const refresh = async () => {
            try {
                const response = await fetch(alerts.dataset.notifications, {credentials: 'same-origin'});
                const result = await response.json();
                if (result.ok) {
                    alerts.querySelector('[data-unread]').textContent = result.data.unread || '';
                    const text = result.data.unread + ' unread notifications';
                    const live = alerts.querySelector('[data-unread-label]');
                    if (live && live.textContent !== text) live.textContent = text;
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
                match.setCustomValidity(match.value && match.value !== (form.elements.new_password || form.elements.password).value ? 'Passwords must match.' : '');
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
                field.closest('.field').append(note);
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
    const toggle = document.querySelector('.shell-toggle-close');
    if (!toggle) return;
    const nav = document.getElementById('admin-navigation');
    const main = document.querySelector('.admin-page .portal > main');
    const desktop = matchMedia('(min-width: 992px)');
    let compact = false;
    try { compact = localStorage.getItem('arena-admin-sidebar') === 'closed'; } catch {}
    const display = expanded => {
        document.body.classList.toggle('sidebar-closed', !expanded);
        toggle.setAttribute('aria-expanded', String(expanded));
        if (main) main.inert = !desktop.matches && expanded;
        const label = expanded ? 'Collapse navigation' : 'Expand navigation';
        toggle.setAttribute('aria-label', label);
        toggle.title = label;
        toggle.dataset.expanded = String(expanded);
    };
    toggle.hidden = false;
    const reset = () => display(desktop.matches && !compact);
    reset();
    requestAnimationFrame(() => requestAnimationFrame(() => document.body.classList.add('sidebar-ready')));
    toggle.addEventListener('click', () => {
        const expanded = document.body.classList.contains('sidebar-closed');
        display(expanded);
        if (desktop.matches) {
            compact = !expanded;
            try { localStorage.setItem('arena-admin-sidebar', compact ? 'closed' : 'open'); } catch {}
        }
    });
    desktop.addEventListener('change', reset);
    document.addEventListener('click', event => {
        if (!desktop.matches && !document.body.classList.contains('sidebar-closed') && !nav.contains(event.target)) { display(false); toggle.focus(); }
        document.querySelectorAll('.record-actions[open]').forEach(menu => {
            if (!menu.contains(event.target)) menu.open = false;
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const menu = event.target.closest('.record-actions[open]');
        if (menu) { menu.open = false; menu.querySelector('summary').focus(); }
        else if (!desktop.matches && !document.body.classList.contains('sidebar-closed')) { display(false); toggle.focus(); }
    });
});

document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('.overview-period');
    const period = form?.querySelector('[name="overview_period"]');
    if (!period) return;
    const sync = () => {
        form.querySelectorAll('[data-overview-period]').forEach(group => {
            const active = group.dataset.overviewPeriod.split(' ').includes(period.value);
            group.hidden = !active;
            group.querySelectorAll('input,select').forEach(input => { input.disabled = !active; input.required = active; });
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


document.addEventListener('DOMContentLoaded', () => {
    const feedback = document.getElementById('connection');
    if (!feedback) return;
    const update = () => {
        feedback.hidden = navigator.onLine;
        feedback.textContent = navigator.onLine ? '' : 'You are offline. Reconnect and check My Bookings before retrying a payment.';
    };
    update();
    window.addEventListener('offline', update);
    window.addEventListener('online', update);
    document.querySelectorAll('input[type=password]').forEach(input => {
        const wrapper = document.createElement('span');
        wrapper.className = 'secret';
        const label = input.closest('label');
        if (!label) return;
        input.id = 'secret-' + input.name;
        label.htmlFor = input.id;
        const group = document.createElement('div');
        group.className = 'field';
        label.replaceWith(group);
        label.removeAttribute('class');
        group.append(label, wrapper);
        const error = label.querySelector('.field-error');
        if (error) group.append(error);
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'Show';
        button.setAttribute('aria-controls', input.id);
        button.setAttribute('aria-label', 'Show ' + label.querySelector('span').textContent.replace('*','').trim());
        wrapper.append(input, button);
        button.addEventListener('click', () => {
            input.type = input.type === 'password' ? 'text' : 'password';
            button.textContent = input.type === 'password' ? 'Show' : 'Hide';
            button.setAttribute('aria-label', button.textContent + ' ' + label.querySelector('span').textContent.replace('*','').trim());
        });
    });
});

// Native modal preserves scroll position and provides keyboard focus containment.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-sport-dialog]').forEach(link => {
        const dialog = document.getElementById(link.dataset.sportDialog);
        if (!dialog || typeof dialog.showModal !== 'function') return;
        link.setAttribute('aria-haspopup', 'dialog');
        link.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            dialog.showModal();
            document.documentElement.classList.add('sport-dialog-open');
        });
        dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
        dialog.addEventListener('close', () => {
            document.documentElement.classList.remove('sport-dialog-open');
            link.focus({preventScroll:true});
        });
    });
});

document.addEventListener('DOMContentLoaded', () => {
    function bindSchedule(form) {
        const date = form.querySelector('input[name="date"]');
        const strip = form.querySelector('.schedule-dates');
        const status = form.querySelector('.schedule-status');
        const next = form.querySelector('button[value="courts"]');
        let pending;
        const arrows = () => {
            form.querySelector('[data-date-prev]').disabled = strip.scrollLeft < 2;
            form.querySelector('[data-date-next]').disabled = strip.scrollLeft + strip.clientWidth >= strip.scrollWidth - 2;
        };
        strip.addEventListener('scroll', arrows, {passive:true});
        form.querySelector('[data-date-prev]').onclick = () => strip.scrollBy({left:-strip.clientWidth,behavior:'smooth'});
        form.querySelector('[data-date-next]').onclick = () => strip.scrollBy({left:strip.clientWidth,behavior:'smooth'});
        arrows();
        async function update() {
            if (pending) pending.abort();
            const request = new AbortController();
            pending = request;
            const data = new URLSearchParams(new FormData(form));
            data.set('step','schedule');
            data.delete('start');
            const url = new URL(form.action || location.href, location.href);
            url.search = data.toString();
            next.disabled = true;
            form.setAttribute('aria-busy','true');
            status.textContent = 'Checking available times…';
            try {
                const response = await fetch(url, {signal:request.signal,credentials:'same-origin'});
                if (!response.ok) throw Error('Schedule unavailable');
                const doc = new DOMParser().parseFromString(await response.text(),'text/html');
                const fresh = doc.querySelector('.schedule-form');
                if (!fresh) throw Error('Schedule unavailable');
                if (pending !== request) return;
                const left = strip.scrollLeft;
                const active = document.activeElement;
                const selectedDate = active?.dataset?.scheduleDate;
                const name = active?.name;
                form.replaceWith(fresh);
                bindSchedule(fresh);
                fresh.querySelector('.schedule-dates').scrollLeft = left;
                const focus = selectedDate ? [...fresh.querySelectorAll('[data-schedule-date]')].find(b=>b.dataset.scheduleDate===selectedDate) : name ? [...fresh.elements].find(el=>el.name===name && (el.type!=='radio'||el.checked)) : null;
                focus?.focus({preventScroll:true});
                history.replaceState(history.state,'',url);
                fresh.querySelector('.schedule-status').textContent = 'Available times updated.';
            } catch(error) {
                if (error.name==='AbortError') return;
                status.textContent = 'Unable to update times. Change your selection to try again.';
                form.removeAttribute('aria-busy');
            }
        }
        form.querySelectorAll('[data-schedule-date]').forEach(button => button.addEventListener('click', () => { date.value=button.dataset.scheduleDate; update(); }));
        form.querySelectorAll('select[name="duration"], input[name="format"]').forEach(control=>control.addEventListener('change',update));
    }
    document.querySelectorAll('.schedule-form').forEach(bindSchedule);
});


// Preserve the administrative workspace position on server-side table sorting.
// Bookings already uses an in-place request; only persist when the document leaves.
(() => {
    const main = document.querySelector('.admin-page .portal > main');
    if (!main) return;
    const key = 'arena-admin-sort-position';
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        sessionStorage.removeItem(key);
        if (saved && saved.url === location.href) {
            const restore = () => {
                main.scrollTop = saved.top;
                window.scrollTo(0, saved.windowTop);
                const region = main.querySelectorAll('.table-responsive')[saved.table];
                if (region) region.scrollLeft = saved.left;
                const link = region?.querySelector('th[aria-sort] .column-sort');
                link?.focus({preventScroll:true});
            };
            restore();
            requestAnimationFrame(restore);
        }
    } catch (_) {}
    let pending = null;
    document.addEventListener('click', event => {
        pending = null;
        const link = event.target.closest('a.column-sort, .pager a');
        if (!link || !main.contains(link) || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const region = link.closest('.table-responsive');
        pending = {url:link.href,top:main.scrollTop,windowTop:window.scrollY,
            table:Array.from(main.querySelectorAll('.table-responsive')).indexOf(region),left:region?.scrollLeft || 0};
    }, true);
    window.addEventListener('pagehide', () => {
        if (pending) try { sessionStorage.setItem(key,JSON.stringify(pending)); } catch (_) {}
    });
})();


// Overview analytics are independent of the detailed report chart renderer.
document.addEventListener('DOMContentLoaded', () => {
    if (!window.Chart) return;
    const number = new Intl.NumberFormat('en-MY');
    const money = new Intl.NumberFormat('en-MY',{style:'currency',currency:'MYR',currencyDisplay:'narrowSymbol'});
    const status = {'Confirmed':'#39734e','Completed':'#147d78','Forming':'#71973d','At risk':'#b96c24','Pending payment':'#b38b28','Cancelled':'#b34d50','Expired':'#687780'};
    document.querySelectorAll('canvas[data-overview-chart]').forEach(canvas => {
        const {labels,series,unit,type} = JSON.parse(canvas.dataset.overviewChart);
        const donut = type==='doughnut', horizontal=type==='horizontal', line=type==='line';
        const format = v => unit==='RM'?money.format(v):number.format(v)+(unit==='%'?'%':unit==='hours'?' h':'');
        const colors=['#24583b','#2563b5'];
        const display=labels.map(v=>/^\d{4}-\d{2}$/.test(v)?new Intl.DateTimeFormat('en-MY',{month:'short',year:'2-digit',timeZone:'UTC'}).format(new Date(v+'-01T00:00:00Z')):v);
        const datasets=Object.entries(series).map(([label,data],i)=>({
            label,data,borderColor:donut?'#fff':colors[i%2],
            backgroundColor:donut?labels.map(v=>status[v]||['#24583b','#2563b5','#638f36','#b96c24','#7862a3','#147d78','#687780'][labels.indexOf(v)%7]):unit==='RM'?data.map(v=>v<0?'#b34d50':'#39734e'):colors[i%2],
            borderWidth:donut?2:line?2:0,borderDash:line&&i===1?[6,3]:[],pointStyle:i===1?'rectRot':'circle',
            pointRadius:line?3:0,pointHoverRadius:5,tension:0,borderRadius:line||donut?0:4
        }));
        const axis={beginAtZero:true,ticks:{precision:unit==='count'?0:undefined,callback:format,color:'#506158',font:{size:11}},grid:{color:'#e4eae5'}};
        const category={ticks:{autoSkip:!horizontal,maxRotation:0,color:'#506158',font:{size:11}},grid:{display:false}};
        new Chart(canvas,{type:horizontal?'bar':type,data:{labels:display,datasets},options:{
            responsive:true,maintainAspectRatio:false,indexAxis:horizontal?'y':'x',animation:matchMedia('(prefers-reduced-motion: reduce)').matches?false:{},
            interaction:{mode:line?'index':'nearest',intersect:false},
            scales:donut?{}:horizontal?{x:axis,y:category}:{x:category,y:axis},
            plugins:{legend:{display:donut||line||datasets.length>1,position:'bottom',labels:{usePointStyle:true,boxWidth:9,font:{size:11},color:'#294637'}},
                tooltip:{callbacks:{label:item=>{
                    const total=donut?item.dataset.data.reduce((a,b)=>a+Number(b),0):0;
                    return (donut?item.label:item.dataset.label)+': '+format(item.raw)+(total?' ('+number.format(Math.round(1000*item.raw/total)/10)+'%)':'');
                }}}}
        }});
    });
});
