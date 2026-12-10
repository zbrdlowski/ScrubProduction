(() => {
  'use strict';
  const app = document.getElementById('sc-app');
  if (!app) return;
  const config = JSON.parse(document.getElementById('sc-config').textContent);
  const el = id => document.getElementById('sc-' + id);
  const form = el('form');
  const dialog = el('dialog');
  const fields = ['title', 'publish_date', 'publish_time', 'platform', 'content_type', 'status', 'caption', 'notes', 'asset_url', 'published_url', 'thumbnail_url'];
  const statusOrder = Object.keys(config.statuses);
  const statusHelp = {
    idea: 'An idea or brief waiting for production.',
    in_progress: 'The content is being written, filmed or edited.',
    created: 'The content is ready to upload.',
    uploaded: 'The content has been uploaded to the social platform.',
    scheduled: 'The publication schedule has been set in the social platform.',
    published: 'The post is live.'
  };
  let month = config.today.slice(0, 7);
  let posts = [];
  let tasks = [];
  let taskMode = false;
  let draggedTask = null;
  let planning = false;
  let editing = null;
  let initialForm = '';
  let busy = false;
  let requestNumber = 0;
  let loaded = false;
  const pad = n => String(n).padStart(2, '0');
  const localDate = value => new Date(value + 'T12:00:00');
  const monthLabel = value => localDate(value + '-01').toLocaleDateString('en-GB', {month: 'long', year: 'numeric'});
  const dayLabel = value => localDate(value).toLocaleDateString('en-GB', {weekday: 'long', day: 'numeric', month: 'long', year: 'numeric'});
  function node(tag, className, text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  }
  function message(text, error = false) {
    el('message').textContent = text;
    el('message').classList.toggle('sc-error', error);
    el('message').hidden = !text;
  }
  function formError(text) {
    el('form-error').textContent = text;
    el('form-error').hidden = !text;
    if (text) el('form-error').scrollIntoView({block: 'nearest'});
  }
  async function request(params, data) {
    const response = await fetch('scripts/social_calendar/api.php?' + new URLSearchParams(params), {
      method: data ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
      headers: data ? {'Content-Type': 'application/json', 'X-CSRF-Token': config.csrf} : {},
      body: data ? JSON.stringify(data) : undefined
    });
    let payload;
    try { payload = await response.json(); } catch (_) { throw new Error('The server could not process the request. Please refresh and try again.'); }
    if (!response.ok || !payload.ok) throw new Error(payload.error || 'The operation could not be completed.');
    return payload;
  }
  function safeLink(value) {
    try {
      const url = new URL(value);
      return ['https:', 'http:'].includes(url.protocol) && !url.username && !url.password ? url.href : '';
    } catch (_) { return ''; }
  }
  function publishedLink(post) {
    const url = safeLink(post.published_url);
    if (!url) return null;
    const link = node('a', 'sc-published-link');
    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.draggable = false;
    link.title = 'Open published post in a new tab';
    link.setAttribute('aria-label', 'Open ' + post.title + ' in a new tab');
    const asset = safeLink(post.asset_url);
    const imageUrl = safeLink(post.thumbnail_url) || (asset && /\.(?:png|jpe?g|webp|gif|avif)$/i.test(new URL(asset).pathname) ? asset : '');
    if (imageUrl) {
      const image = node('img', 'sc-post-thumbnail');
      image.alt = 'Preview of ' + post.title;
      image.loading = 'lazy';
      image.decoding = 'async';
      image.referrerPolicy = 'no-referrer';
      image.draggable = false;
      image.addEventListener('error', () => image.remove(), {once: true});
      image.src = imageUrl;
      link.append(image);
    }
    const action = node('span', 'sc-open-post');
    action.setAttribute('aria-hidden', 'true');
    const fallback = node('span', 'sc-platform-fallback', '↗');
    action.append(fallback);
    const platformIcons = {
      facebook: 'facebook', tiktok: 'tiktok', instagram: 'instagram', whatsapp: 'whatsapp',
      linkedin: 'linkedin', snapchat: 'snapchat', pinterest: 'pinterest', youtube: 'youtube',
      spotify: 'spotify', messenger: 'messenger', telegram: 'telegram',
      whatsapp_business: 'whatsapp-business', 'whatsapp-business': 'whatsapp-business'
    };
    const iconName = Object.prototype.hasOwnProperty.call(platformIcons, post.platform) ? platformIcons[post.platform] : '';
    if (iconName) {
      const icon = node('img', 'sc-platform-icon');
      icon.alt = '';
      icon.draggable = false;
      icon.hidden = true;
      icon.addEventListener('load', () => { icon.hidden = false; fallback.hidden = true; }, {once: true});
      icon.addEventListener('error', () => { icon.remove(); fallback.hidden = false; }, {once: true});
      icon.src = 'images/icons/' + iconName + '.png';
      action.append(icon);
    }
    link.append(action);
    return link;
  }
  function render() {
    el('month').textContent = monthLabel(month);
    const visible = posts.filter(post => (!el('platform-filter').value || post.platform === el('platform-filter').value)
      && (!el('status-filter').value || post.status === el('status-filter').value));
    const buckets = new Map();
    visible.forEach(post => {
      if (!buckets.has(post.publish_date)) buckets.set(post.publish_date, []);
      buckets.get(post.publish_date).push(post);
    });
    el('total').textContent = loaded ? posts.length : '—';
    el('production').textContent = loaded ? posts.filter(post => !['scheduled', 'published'].includes(post.status)).length : '—';
    el('scheduled').textContent = loaded ? posts.filter(post => post.status === 'scheduled').length : '—';
    el('published').textContent = loaded ? posts.filter(post => post.status === 'published').length : '—';
    const first = localDate(month + '-01');
    const offset = (first.getDay() + 6) % 7;
    const days = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
    const grid = document.createDocumentFragment();
    let row;
    for (let cell = 0; cell < Math.ceil((offset + days) / 7) * 7; cell++) {
      if (cell % 7 === 0) { row = node('tr'); grid.append(row); }
      const td = node('td');
      row.append(td);
      const day = cell - offset + 1;
      if (day < 1 || day > days) { td.className = 'sc-blank'; continue; }
      const date = month + '-' + pad(day);
      td.dataset.date = date;
      const dayPosts = buckets.get(date) || [];
      if (dayPosts.length) {
        const leastAdvanced = dayPosts.reduce((a, b) => statusOrder.indexOf(a.status) <= statusOrder.indexOf(b.status) ? a : b);
        td.classList.add('sc-status-' + leastAdvanced.status);
      }
      if (date === config.today) td.classList.add('sc-is-today');
      const add = node('button', 'sc-day-add');
      add.type = 'button';
      add.dataset.addDate = date;
      add.setAttribute('aria-label', 'Add post for ' + dayLabel(date));
      if (date === config.today) add.setAttribute('aria-current', 'date');
      add.append(node('span', 'sc-day-number', day), node('span', 'sc-day-plus', '+'));
      td.append(add);
      dayPosts.forEach(post => {
        const button = node('div', 'sc-event sc-status-' + post.status);
        button.dataset.postId = post.id;
        button.draggable = true;
        const detail = (post.publish_time || 'Time TBD') + ' · ' + config.platforms[post.platform];
        const status = config.content_types[post.content_type] + ' · ' + config.statuses[post.status];
        button.title = post.title + '\n' + detail + '\n' + status;
        const edit = node('button', 'sc-event-edit');
        edit.type = 'button';
        edit.setAttribute('aria-label', 'Edit ' + post.title + ', ' + detail + ', ' + status);
        edit.append(node('span', 'sc-event-title', post.title), node('span', 'sc-event-detail', detail), node('span', 'sc-event-status', status));
        button.append(edit);
        const link = publishedLink(post);
        if (link) button.append(link);
        td.append(button);
      });
    }
    el('days').replaceChildren(grid);
    el('count').textContent = loaded
      ? (visible.length ? visible.length + ' of ' + posts.length + ' posts shown' : (posts.length ? 'No posts match your filters.' : 'No posts yet. Click a day to plan your first post.'))
      : 'Posts are not loaded.';
    el('prev').disabled = month === '1000-01';
    el('next').disabled = month === '9999-12';
  }
  function renderTasks() {
    const expanded = new Set(Array.from(el('tasks').querySelectorAll('details[open]')).map(item => item.dataset.taskId));
    const list = document.createDocumentFragment();
    tasks.forEach(task => {
      const item = node('details', 'sc-task sc-status-' + task.status);
      item.dataset.taskId = task.id;
      item.open = expanded.has(String(task.id));
      const summary = node('summary');
      summary.draggable = true;
      summary.title = 'Drag onto a calendar day, or expand to edit and plan';
      summary.append(node('strong', '', task.title), node('span', 'sc-task-status', config.statuses[task.status]));
      const body = node('div', 'sc-task-body');
      body.append(node('p', 'sc-muted', config.platforms[task.platform] + ' · ' + config.content_types[task.content_type]));
      if (task.caption) body.append(node('p', '', task.caption));
      if (task.notes) body.append(node('p', 'sc-muted', task.notes));
      if (!task.caption && !task.notes) body.append(node('p', 'sc-muted', 'No details yet. Use Edit to add your brief.'));
      const link = publishedLink(task);
      if (link) body.append(link);
      const actions = node('div', 'sc-task-actions');
      ['Edit', 'Plan'].forEach(label => {
        const button = node('button', 'btn sc-subtle', label);
        button.type = 'button';
        button.dataset.taskAction = label.toLowerCase();
        actions.append(button);
      });
      body.append(actions);
      item.append(summary, body);
      list.append(item);
    });
    if (!tasks.length) list.append(node('p', 'sc-muted sc-task-hint', loaded ? 'No unscheduled tasks yet. Add your first idea.' : 'Tasks are not loaded.'));
    el('tasks').replaceChildren(list);
    el('task-count').textContent = loaded ? '(' + tasks.length + ')' : '';
  }
  async function load(clearMessage = true) {
    const sequence = ++requestNumber;
    const requestedMonth = month;
    if (clearMessage) message('');
    loaded = false;
    posts = [];
    tasks = [];
    render();
    renderTasks();
    el('count').textContent = 'Loading posts…';
    app.querySelector('.sc-calendar').setAttribute('aria-busy', 'true');
    el('refresh').disabled = true;
    try {
      const result = await request({month: requestedMonth});
      if (sequence !== requestNumber) return;
      posts = result.posts;
      tasks = result.tasks || [];
      loaded = true;
      render();
      renderTasks();
      return true;
    } catch (error) {
      if (sequence !== requestNumber) return;
      message(error.message + ' Use Refresh to try again.', true);
      render();
      renderTasks();
      return false;
    } finally {
      if (sequence === requestNumber) {
        app.querySelector('.sc-calendar').setAttribute('aria-busy', 'false');
        el('refresh').disabled = false;
      }
    }
  }
  function dataFromForm() {
    return Object.fromEntries(fields.map(field => [field, form.elements.namedItem(field).value]));
  }
  function updateStatusHelp() { el('status-help').textContent = statusHelp[el('status').value]; }
  function openPost(date, post = null, asTask = false) {
    if (busy || planning) return;
    taskMode = asTask;
    editing = post;
    form.reset();
    const defaults = {publish_date: date, platform: 'instagram', content_type: 'reel', status: 'idea'};
    fields.forEach(field => { form.elements.namedItem(field).value = post ? (post[field] || '') : (defaults[field] || ''); });
    if (!asTask && post && !post.publish_date) el('date').value = date;
    el('date').required = !asTask;
    el('date-field').hidden = asTask;
    el('time-field').hidden = asTask;
    el('dialog-title').textContent = asTask ? (post ? 'Edit task' : 'New task / idea') : (post ? (post.publish_date ? 'Edit post' : 'Plan task') : 'New post');
    el('save').textContent = asTask ? 'Save task' : 'Save post';
    el('delete-confirm').querySelector('p').textContent = asTask ? 'Delete this task? This cannot be undone.' : 'Delete this post? This cannot be undone.';
    el('delete-yes').textContent = asTask ? 'Delete task' : 'Delete post';
    el('delete').hidden = !post;
    el('return-task').hidden = asTask || !post || !post.publish_date;
    el('delete-confirm').hidden = true;
    el('meta').textContent = post ? 'Last updated: ' + post.updated_at : '';
    formError('');
    updateStatusHelp();
    initialForm = JSON.stringify(dataFromForm());
    dialog.showModal();
    dialog.scrollTop = 0;
    el('title-input').focus();
  }
  function closePost() {
    if (busy) return;
    if (JSON.stringify(dataFromForm()) !== initialForm && !window.confirm('Discard your unsaved changes?')) return;
    dialog.close();
  }
  function setBusy(value) {
    busy = value;
    Array.from(form.elements).forEach(control => { control.disabled = value; });
    el('save').textContent = value ? 'Saving…' : (taskMode ? 'Save task' : 'Save post');
  }
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !form.reportValidity()) return;
    const data = dataFromForm();
    if (editing) { data.id = editing.id; data.version = editing.version; }
    formError('');
    setBusy(true);
    try {
      await request({action: taskMode ? 'save_task' : 'save'}, data);
      dialog.close();
      if (!taskMode) month = data.publish_date.slice(0, 7);
      message(taskMode ? 'Task saved.' : 'Post saved.');
      await load(false);
    } catch (error) { formError(error.message); }
    finally { setBusy(false); }
  });
  el('delete-yes').addEventListener('click', async () => {
    if (busy || !editing) return;
    formError('');
    setBusy(true);
    try {
      await request({action: 'delete'}, {id: editing.id, version: editing.version});
      dialog.close();
      message(taskMode ? 'Task deleted.' : 'Post deleted.');
      await load(false);
    } catch (error) { formError(error.message); }
    finally { setBusy(false); }
  });
  el('days').addEventListener('click', event => {
    if (event.target.closest('a')) return;
    const postButton = event.target.closest('[data-post-id]');
    if (postButton) {
      const post = posts.find(item => item.id === Number(postButton.dataset.postId));
      if (post) openPost(post.publish_date, post);
      return;
    }
    const day = event.target.closest('[data-date]');
    if (day) openPost(day.dataset.date);
  });
  el('new').addEventListener('click', () => openPost(month === config.today.slice(0, 7) ? config.today : month + '-01'));
  el('new-task').addEventListener('click', () => openPost('', null, true));
  el('return-task').addEventListener('click', () => {
    if (busy || !editing) return;
    // Save any edits together with the return to ideas, including the optional time.
    taskMode = true;
    el('date').required = false;
    el('date-field').hidden = true;
    el('time-field').hidden = true;
    el('return-task').hidden = true;
    el('dialog-title').textContent = 'Edit task';
    el('save').textContent = 'Save task';
    form.requestSubmit();
  });
  el('tasks').addEventListener('click', event => {
    const button = event.target.closest('[data-task-action]');
    if (!button) return;
    const task = tasks.find(item => item.id === Number(button.closest('[data-task-id]').dataset.taskId));
    if (task) openPost(month === config.today.slice(0, 7) ? config.today : month + '-01', task, button.dataset.taskAction === 'edit');
  });
  function clearDrag() {
    app.querySelectorAll('.sc-drop-target, .sc-task-dragging').forEach(item => item.classList.remove('sc-drop-target', 'sc-task-dragging'));
  }
  el('tasks').addEventListener('dragstart', event => {
    const item = event.target.closest('[data-task-id]');
    if (!item || planning || busy || !loaded) { event.preventDefault(); return; }
    draggedTask = tasks.find(task => task.id === Number(item.dataset.taskId));
    if (!draggedTask) { event.preventDefault(); return; }
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('application/x-social-calendar-task', String(draggedTask.id));
    item.classList.add('sc-task-dragging');
  });
  el('tasks').addEventListener('dragend', () => { draggedTask = null; clearDrag(); });
  el('days').addEventListener('dragstart', event => {
    if (event.target.closest('a')) { event.preventDefault(); return; }
    const item = event.target.closest('[data-post-id]');
    if (!item || planning || busy || !loaded) { event.preventDefault(); return; }
    draggedTask = posts.find(post => post.id === Number(item.dataset.postId));
    if (!draggedTask) { event.preventDefault(); return; }
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('application/x-social-calendar-task', String(draggedTask.id));
    item.classList.add('sc-task-dragging');
  });
  el('days').addEventListener('dragend', () => { draggedTask = null; clearDrag(); });
  el('days').addEventListener('dragover', event => {
    const day = event.target.closest('[data-date]');
    if (!day || !draggedTask || planning) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    app.querySelectorAll('.sc-drop-target').forEach(item => item.classList.remove('sc-drop-target'));
    day.classList.add('sc-drop-target');
  });
  el('days').addEventListener('dragleave', event => {
    const day = event.target.closest('[data-date]');
    if (day && !day.contains(event.relatedTarget)) day.classList.remove('sc-drop-target');
  });
  el('days').addEventListener('drop', async event => {
    const day = event.target.closest('[data-date]');
    if (!day || !draggedTask || planning) return;
    event.preventDefault();
    const task = draggedTask;
    const date = day.dataset.date;
    draggedTask = null;
    clearDrag();
    if (task.publish_date === date) return;
    await moveItem(task, date);
  });
  const taskPanel = app.querySelector('.sc-task-panel');
  taskPanel.addEventListener('dragover', event => {
    if (!draggedTask || !draggedTask.publish_date || planning) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    taskPanel.classList.add('sc-drop-target');
  });
  taskPanel.addEventListener('dragleave', event => {
    if (!taskPanel.contains(event.relatedTarget)) taskPanel.classList.remove('sc-drop-target');
  });
  taskPanel.addEventListener('drop', async event => {
    if (!draggedTask || !draggedTask.publish_date || planning) return;
    event.preventDefault();
    const post = draggedTask;
    draggedTask = null;
    clearDrag();
    await moveItem(post, null);
  });
  async function moveItem(task, date) {
    planning = true;
    el('tasks').setAttribute('aria-busy', 'true');
    try {
      await request({action: task.publish_date ? 'move_post' : 'plan_task'}, {id: task.id, version: task.version, publish_date: date});
      if (date) month = date.slice(0, 7);
      message(date ? 'Post moved to ' + dayLabel(date) + '.' : 'Post returned to Tasks & ideas.');
      const refreshed = await load(false);
      planning = false;
      const post = posts.find(item => item.id === task.id);
      if (refreshed && post && !task.publish_date && date) openPost(date, post);
    } catch (error) { message(error.message, true); }
    finally { planning = false; el('tasks').setAttribute('aria-busy', 'false'); }
  }
  function shiftMonth(amount) {
    const date = localDate(month + '-01');
    date.setMonth(date.getMonth() + amount);
    month = date.getFullYear() + '-' + pad(date.getMonth() + 1);
    load();
  }
  el('prev').addEventListener('click', () => shiftMonth(-1));
  el('next').addEventListener('click', () => shiftMonth(1));
  el('today').addEventListener('click', () => { month = config.today.slice(0, 7); load(); });
  el('refresh').addEventListener('click', () => load());
  el('platform-filter').addEventListener('change', render);
  el('status-filter').addEventListener('change', render);
  el('status').addEventListener('change', updateStatusHelp);
  ['close', 'cancel'].forEach(id => el(id).addEventListener('click', closePost));
  dialog.addEventListener('cancel', event => { event.preventDefault(); closePost(); });
  el('delete').addEventListener('click', () => { el('delete-confirm').hidden = false; el('delete-yes').focus(); });
  el('delete-no').addEventListener('click', () => { el('delete-confirm').hidden = true; el('delete').focus(); });
  load();
})();
