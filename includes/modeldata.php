<style>
  .mf-shell{width:100%}.mf-hero{position:relative;overflow:hidden;padding:28px;margin-bottom:20px;border:1px solid rgba(255,255,255,.08);border-radius:18px;background:linear-gradient(135deg,#17202b,#202f3f 58%,#173c43)}
  .mf-hero:after{content:'';position:absolute;width:230px;height:230px;right:-65px;top:-105px;border-radius:50%;background:rgba(32,201,151,.14)}.mf-kicker{color:#63e6be;font-size:.78rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase}.mf-title{color:#fff;font-size:2rem;font-weight:800;margin:6px 0}.mf-subtitle{color:#b9c7d5;max-width:780px;margin:0}.mf-stats{display:flex;gap:10px;flex-wrap:wrap;margin-top:20px}.mf-stat{color:#d7e2ec;padding:7px 12px;border:1px solid rgba(255,255,255,.08);border-radius:999px;background:rgba(9,15,22,.45)}.mf-stat strong{color:#fff}
  .mf-panel{padding:20px;margin-bottom:18px;border:1px solid #344250;border-radius:15px;background:#202a35;box-shadow:0 12px 30px rgba(0,0,0,.13)}.mf-panel h2{color:#f6f8fa;font-size:1.25rem;font-weight:750;margin:0 0 4px}.mf-muted{color:#9fb0c1}.mf-search{display:flex;gap:10px;margin-top:16px}.mf-search-wrap{position:relative;flex:1}.mf-input,.mf-select{width:100%;height:44px;padding:9px 12px;color:#eef4fa;background:#18212b;border:1px solid #415161;border-radius:10px;outline:0}.mf-input:focus,.mf-select:focus{border-color:#20c997;box-shadow:0 0 0 3px rgba(32,201,151,.14)}.mf-select:disabled{opacity:.48}.mf-button{height:44px;padding:0 18px;font-weight:750;color:#071712;background:#36d8a5;border:0;border-radius:10px;cursor:pointer}.mf-button:hover{background:#63e6be}.mf-button:disabled{opacity:.45;cursor:not-allowed}
  .mf-suggestions{display:none;position:absolute;z-index:20;left:0;right:0;top:calc(100% + 5px);max-height:310px;overflow:auto;padding:6px;background:#111922;border:1px solid #40505f;border-radius:10px;box-shadow:0 18px 38px rgba(0,0,0,.35)}.mf-suggestions.open{display:block}.mf-suggestion{width:100%;padding:9px 10px;text-align:left;color:#ecf2f8;background:transparent;border:0;border-radius:7px;cursor:pointer}.mf-suggestion:hover,.mf-suggestion:focus{background:#263646;outline:0}.mf-suggestion strong{color:#63e6be;margin-right:8px}.mf-divider{display:flex;align-items:center;gap:12px;margin:18px 0;color:#76899b;font-size:.82rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase}.mf-divider:before,.mf-divider:after{content:'';height:1px;flex:1;background:#3a4855}.mf-steps{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.mf-label{display:block;margin-bottom:6px;color:#b8c5d1;font-size:.82rem;font-weight:700}
  .mf-status{display:none;padding:11px 13px;margin-bottom:16px;border-radius:10px}.mf-status.show{display:block}.mf-status.error{color:#ffd5d8;background:rgba(220,53,69,.15);border:1px solid rgba(220,53,69,.35)}.mf-status.info{color:#cfe5ff;background:rgba(0,123,255,.12);border:1px solid rgba(0,123,255,.28)}.mf-spinner{display:inline-block;width:16px;height:16px;margin-right:7px;vertical-align:-3px;border:2px solid rgba(255,255,255,.25);border-top-color:#63e6be;border-radius:50%;animation:mfspin .7s linear infinite}@keyframes mfspin{to{transform:rotate(360deg)}}
  .mf-result{overflow:hidden;margin-bottom:18px;background:#1a232d;border:1px solid #3b4a58;border-radius:14px}.mf-result-head{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:17px 18px;background:linear-gradient(90deg,#263646,#203e43)}.mf-code-label{color:#9fb0c1;font-size:.72rem;font-weight:800;letter-spacing:.11em;text-transform:uppercase}.mf-code{color:#fff;font-size:1.65rem;font-weight:850;letter-spacing:.04em}.mf-copy{padding:8px 11px;color:#eaf3f8;background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.18);border-radius:9px;cursor:pointer}.mf-body{padding:18px}.mf-section-title{display:flex;align-items:center;justify-content:space-between;margin:0 0 10px;color:#f2f6fa;font-size:1rem;font-weight:760}.mf-count{padding:3px 8px;color:#8fa2b4;background:#263441;border-radius:999px;font-size:.78rem}.mf-table-wrap{overflow:auto;margin-bottom:20px}.mf-table{width:100%;min-width:650px;border-collapse:collapse}.mf-table th{padding:9px 11px;text-align:left;color:#9fb0c1;background:#151d25;border-bottom:1px solid #354453;font-size:.74rem;letter-spacing:.06em;text-transform:uppercase}.mf-table td{padding:9px 11px;color:#e1e8ef;border-bottom:1px solid #2e3a46}.mf-table tr:last-child td{border-bottom:0}.mf-empty{padding:15px;text-align:center;color:#8fa2b4;border:1px dashed #3b4b59;border-radius:10px}
  @media(max-width:900px){.mf-steps{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:560px){.mf-hero{padding:21px}.mf-title{font-size:1.55rem}.mf-search{flex-direction:column}.mf-steps{grid-template-columns:1fr}.mf-result-head{align-items:flex-start}}
</style>

<div class="mf-shell" id="modelFinder">
  <header class="mf-hero">
    <div class="mf-kicker">Scrub Production Database</div>
    <h1 class="mf-title">Motorcycle Model Finder</h1>
    <p class="mf-subtitle">Search by model code or select a motorcycle below.</p>
    <div class="mf-stats" aria-live="polite">
      <div class="mf-stat"><strong id="mfBrandCount">—</strong> brands</div><div class="mf-stat"><strong id="mfModelCount">—</strong> models</div><div class="mf-stat"><strong id="mfCodeCount">—</strong> model codes</div><div class="mf-stat"><strong id="mfCompatCount">—</strong> compatibility records</div>
    </div>
  </header>

  <section class="mf-panel">
    <h2>Search by model code</h2><div class="mf-muted">Enter a full or partial code.</div>
    <form class="mf-search" id="mfCodeForm" autocomplete="off">
      <div class="mf-search-wrap"><input class="mf-input" id="mfCodeInput" placeholder="e.g. E8X7" maxlength="7" aria-label="Model code" aria-autocomplete="list" aria-controls="mfSuggestions"><div class="mf-suggestions" id="mfSuggestions" role="listbox"></div></div>
      <button class="mf-button" type="submit"><i class="fas fa-search mr-1"></i>Search</button>
    </form>
    <div class="mf-divider" id="mfSelectionHeading">or select a motorcycle</div>
    <div class="mf-steps">
      <div><label class="mf-label" for="mfBrand">Brand</label><select class="mf-select" id="mfBrand"><option value="">Select a brand</option></select></div>
      <div><label class="mf-label" for="mfModel">Model</label><select class="mf-select" id="mfModel" disabled><option value="">Select a brand first</option></select></div>
      <div><label class="mf-label" for="mfRange">Production range</label><select class="mf-select" id="mfRange" disabled><option value="">Select a model first</option></select></div>
      <div><label class="mf-label" for="mfYear">Year (optional)</label><select class="mf-select" id="mfYear" disabled><option value="">Select a production range first</option></select></div>
    </div>
    <button class="mf-copy mt-3" id="mfClearCodeFilter" type="button" hidden>Clear code search</button>
  </section>
  <div class="mf-status" id="mfStatus" role="status" aria-live="polite"></div>
  <section id="mfResults" aria-live="polite"></section>
</div>

<script>
(function(){
  'use strict';
  const endpoint='scripts/model_finder_ajax.php',byId=id=>document.getElementById(id);
  const form=byId('mfCodeForm'),input=byId('mfCodeInput'),suggestions=byId('mfSuggestions'),brand=byId('mfBrand'),model=byId('mfModel'),range=byId('mfRange'),year=byId('mfYear'),status=byId('mfStatus'),results=byId('mfResults');
  let timer = null, controller = null, detailsController = null;
  const optionRequests = new Map();
  const dropdowns = [brand, model, range, year];
  const selectionFields = ['brand', 'model', 'rangeyear', 'exactyear'];
  const selectionLabels = ['Select a brand', 'Select a model', 'Select a production range', 'All years in range'];
  const parentPrompts = ['Select a brand', 'Select a brand first', 'Select a model first', 'Select a production range first'];
  const clearCodeFilter = byId('mfClearCodeFilter');
  const selectionHeading = byId('mfSelectionHeading');
  let catalogueBrands = [];
  let codeGroups = null;

  async function api(action,params,signal){const q=new URLSearchParams(Object.assign({action},params||{})),response=await fetch(endpoint+'?'+q,{headers:{Accept:'application/json'},signal}),data=await response.json().catch(()=>null);if(!response.ok||!data||!data.ok)throw new Error(data&&data.error?data.error:'Unable to load model data.');return data}
  function message(text,type='info'){status.className='mf-status'+(text?' show '+type:'');status.innerHTML='';if(text)status.textContent=text}
  function loading(){status.className='mf-status show info';status.innerHTML='<span class="mf-spinner" aria-hidden="true"></span>Loading registered and compatible models…'}
  function fill(select,items,placeholder){select.innerHTML='';const first=document.createElement('option');first.value='';first.textContent=placeholder;select.appendChild(first);items.forEach(item=>{const option=document.createElement('option');option.value=String(item.value);option.textContent=String(item.label);select.appendChild(option)});select.disabled=!items.length}
  function resetAfter(select) {
    const index = dropdowns.indexOf(select);
    dropdowns.slice(index + 1).forEach((dropdown, offset) => {
      optionRequests.get(dropdown)?.abort();
      fill(dropdown, [], parentPrompts[index + offset + 1]);
    });
    detailsController?.abort();
    results.replaceChildren();
    message('');
  }

  function populateCodeDropdowns(startIndex) {
    let rows = codeGroups.flatMap(group => group.registered);
    dropdowns.forEach((dropdown, index) => {
      const field = selectionFields[index];
      if (index >= startIndex) {
        const parent = dropdowns[index - 1];
        const values = parent && !parent.value ? [] : [...new Set(
          rows.map(row => row[field]).filter(value => value != null && value !== '').map(String)
        )];
        if (index < 2) values.sort((a, b) => a.localeCompare(b, 'en', { numeric: true }));
        if (index === 3) values.sort((a, b) => Number(b) - Number(a));
        fill(dropdown, values.map(value => ({ value, label: value })), values.length ? selectionLabels[index] : parentPrompts[index]);
        if (values.length === 1) dropdown.value = values[0];
      }
      if (dropdown.value) rows = rows.filter(row => String(row[field]) === dropdown.value);
    });
  }

  function setCodeFilter(groups) {
    codeGroups = groups;
    clearCodeFilter.hidden = groups === null;
    selectionHeading.textContent = groups === null ? 'or select a motorcycle' : 'filter by motorcycle';
    if (groups === null) {
      resetAfter(brand);
      fill(brand, catalogueBrands, selectionLabels[0]);
    } else {
      for (const request of optionRequests.values()) request.abort();
      populateCodeDropdowns(0);
    }
  }

  function refineCodeResults(changedDropdown) {
    populateCodeDropdowns(dropdowns.indexOf(changedDropdown) + 1);
    const groups = codeGroups.map(group => {
      const registered = group.registered.filter(row => dropdowns.every(
        (dropdown, index) => !dropdown.value || dropdown.value === String(row[selectionFields[index]])
      ));
      const matchingYears = new Set(registered.map(row => String(row.exactyear)));
      const compatible = range.value || year.value
        ? group.compatible.filter(row => matchingYears.has(String(row.compatyear)))
        : group.compatible;
      return { ...group, registered, compatible };
    }).filter(group => group.registered.length);
    message('');
    render(groups);
  }
  async function options(target, params, placeholder) {
    const request = new AbortController();
    optionRequests.set(target, request);
    try {
      const data = await api('options', params, request.signal);
      if (!request.signal.aborted) fill(target, data.options, placeholder);
    } catch (error) {
      if (!request.signal.aborted) {
        fill(target, [], 'Unable to load options');
        message(error.message, 'error');
      }
    } finally {
      if (optionRequests.get(target) === request) optionRequests.delete(target);
    }
  }

  function cell(row,value){const td=document.createElement('td');td.textContent=value===null||value===undefined||value===''?'—':String(value);row.appendChild(td)}
  function table(headers,rows,fields){if(!rows.length){const empty=document.createElement('div');empty.className='mf-empty';empty.textContent='No records match this selection.';return empty}const wrap=document.createElement('div');wrap.className='mf-table-wrap';const element=document.createElement('table');element.className='mf-table';const thead=document.createElement('thead'),hr=document.createElement('tr');headers.forEach(label=>{const th=document.createElement('th');th.textContent=label;hr.appendChild(th)});thead.appendChild(hr);const tbody=document.createElement('tbody');rows.forEach(data=>{const tr=document.createElement('tr');fields.forEach(field=>cell(tr,data[field]));tbody.appendChild(tr)});element.append(thead,tbody);wrap.appendChild(element);return wrap}
  function title(label,count){const h=document.createElement('h3');h.className='mf-section-title';const name=document.createElement('span');name.textContent=label;const badge=document.createElement('span');badge.className='mf-count';badge.textContent=count+' '+(count===1?'record':'records');h.append(name,badge);return h}
  function render(groups){results.innerHTML='';groups.forEach(group=>{const article=document.createElement('article');article.className='mf-result';const head=document.createElement('div');head.className='mf-result-head';const codeWrap=document.createElement('div'),label=document.createElement('div'),code=document.createElement('div');label.className='mf-code-label';label.textContent='Model code';code.className='mf-code';code.textContent=group.modelcode;codeWrap.append(label,code);const copy=document.createElement('button');copy.type='button';copy.className='mf-copy';copy.innerHTML='<i class="far fa-copy mr-1"></i>Copy';copy.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(group.modelcode)}catch(e){const temp=document.createElement('textarea');temp.value=group.modelcode;document.body.appendChild(temp);temp.select();document.execCommand('copy');temp.remove()}copy.innerHTML='<i class="fas fa-check mr-1"></i>Copied';setTimeout(()=>copy.innerHTML='<i class="far fa-copy mr-1"></i>Copy',1600)});head.append(codeWrap,copy);const body=document.createElement('div');body.className='mf-body';body.append(title('Registered models',group.registered.length),table(['Brand','Model','Year','Production range','Model code'],group.registered,['brand','model','exactyear','rangeyear','modelcode']),title('Compatible models',group.compatible.length),table(['Brand','Compatible model','Year','Model code'],group.compatible,['compatbrand','compatmodel','compatyear','compatcode']));article.append(head,body);results.appendChild(article)});if(!groups.length)message('No matching models found.','info')}
  async function details(params) {
    clearTimeout(timer);
    controller?.abort();
    suggestions.classList.remove('open');
    detailsController?.abort();
    const request = new AbortController();
    detailsController = request;
    loading();
    results.replaceChildren();
    try {
      const data = await api('details', params, request.signal);
      if (request.signal.aborted) return;
      message('');
      if (params.modelcode) setCodeFilter(data.groups.length ? data.groups : null);
      render(data.groups);
    } catch (error) {
      if (!request.signal.aborted) message(error.message, 'error');
    }
  }

  brand.addEventListener('change', () => {
    if (codeGroups) return refineCodeResults(brand);
    resetAfter(brand);
    if (brand.value) options(model, { brand: brand.value }, selectionLabels[1]);
  });
  model.addEventListener('change', () => {
    if (codeGroups) return refineCodeResults(model);
    resetAfter(model);
    if (model.value) options(range, { brand: brand.value, model: model.value }, selectionLabels[2]);
  });
  function selectionParams() {
    return { brand: brand.value, model: model.value, range: range.value };
  }

  range.addEventListener('change', () => {
    if (codeGroups) return refineCodeResults(range);
    resetAfter(range);
    if (!range.value) return;
    const params = selectionParams();
    options(year, params, 'All years in range');
    details(params);
  });
  year.addEventListener('change', () => {
    if (codeGroups) return refineCodeResults(year);
    details({ ...selectionParams(), year: year.value });
  });
  clearCodeFilter.addEventListener('click', () => {
    input.value = '';
    input.dispatchEvent(new Event('input'));
    setCodeFilter(null);
    input.focus();
  });
  form.addEventListener('submit',event=>{event.preventDefault();const code=input.value.trim();if(!code){message('Enter a model code.','error');input.focus();return}details({modelcode:code})});
  input.addEventListener('input',()=>{clearTimeout(timer);if(controller)controller.abort();const q=input.value.trim();if(!q){suggestions.classList.remove('open');suggestions.innerHTML='';return}timer=setTimeout(async()=>{controller=new AbortController();try{const data=await api('search',{q},controller.signal);suggestions.innerHTML='';data.results.forEach(item=>{const button=document.createElement('button'),strong=document.createElement('strong');button.type='button';button.className='mf-suggestion';button.setAttribute('role','option');strong.textContent=item.modelcode;button.append(strong,document.createTextNode(item.summary));button.addEventListener('click',()=>{input.value=item.modelcode;suggestions.classList.remove('open');details({modelcode:item.modelcode})});suggestions.appendChild(button)});suggestions.classList.toggle('open',data.results.length>0)}catch(error){if(error.name!=='AbortError')message(error.message,'error')}},220)});
  document.addEventListener('click',event=>{if(!suggestions.contains(event.target)&&event.target!==input)suggestions.classList.remove('open')});
  (async () => {
    try {
      const data = await api('bootstrap');
      catalogueBrands = data.brands;
      if (!codeGroups) fill(brand, catalogueBrands, selectionLabels[0]);
      byId('mfBrandCount').textContent = data.stats.brands;
      byId('mfModelCount').textContent = data.stats.models;
      byId('mfCodeCount').textContent = data.stats.codes;
      byId('mfCompatCount').textContent = data.stats.compatible;
      const params = new URLSearchParams(location.search);
      const initial = params.get('modelcode') || params.get('scrubcocode');
      if (initial && !detailsController && !input.value) {
        input.value = initial;
        details({ modelcode: initial });
      }
    } catch (error) {
      message(error.message, 'error');
    }
  })();
})();
</script>
