(function () {
  'use strict';
  // Keep this handler in the established application bundle so it is loaded
  // on the registration page together with the rest of the application code.
  document.addEventListener('change', function (event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement)) return;
    const isMaster = target.id === 'select-all-registration-groups';
    const isGroup = target.matches('input[type="checkbox"][name="group_keys[]"]');
    if (!isMaster && !isGroup) return;
    const table = target.closest('table');
    if (!table) return;
    const master = table.querySelector('#select-all-registration-groups');
    if (!master) return;
    const boxes = Array.from(table.querySelectorAll('tbody input[type="checkbox"][name="group_keys[]"]:not(:disabled)'));
    if (isMaster) {
      boxes.forEach(function (box) { box.checked = target.checked; });
      master.indeterminate = false;
      return;
    }
    const selectedCount = boxes.filter(function (box) { return box.checked; }).length;
    master.checked = boxes.length > 0 && selectedCount === boxes.length;
    master.indeterminate = selectedCount > 0 && selectedCount < boxes.length;
  });
})();

$(function(){
  // Bind approval-page controls before unrelated page initializers run.
  initPriceApprovals();
  const JALALI_MONTHS=['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];

  document.addEventListener('change',function(event){
    const select=event.target.closest('form[data-auto-submit-on-change] select');
    if(select && select.value !== '') select.form.requestSubmit();
  });

  document.addEventListener('change',function(event){
    if(event.target && event.target.id==='queue-select-all'){
      document.querySelectorAll('#queue-items-table .queue-item-select').forEach(function(box){box.checked=event.target.checked;});
      if(typeof window.renderQueuePricePreview==='function')window.renderQueuePricePreview();
    }else if(event.target && event.target.classList.contains('queue-item-select')){
      const boxes=Array.from(document.querySelectorAll('#queue-items-table .queue-item-select'));
      const all=document.getElementById('queue-select-all');
      if(all){
        all.checked=boxes.length>0&&boxes.every(function(box){return box.checked;});
        all.indeterminate=boxes.some(function(box){return box.checked;})&&!all.checked;
      }
      if(typeof window.renderQueuePricePreview==='function')window.renderQueuePricePreview();
    }
  });

  function initQueueSaveInline(){
    const form=document.getElementById('queue-price-form');
    if(!form||form._queueInlineBound)return;
    form._queueInlineBound=true;
    const message=document.getElementById('queue-save-message');
    const clearErrors=()=>form.querySelectorAll('.is-invalid').forEach(el=>el.classList.remove('is-invalid'));
    form.addEventListener('input',event=>{if(event.target.matches('input,select,textarea'))event.target.classList.remove('is-invalid');});
    form.addEventListener('change',event=>{if(event.target.matches('input,select,textarea'))event.target.classList.remove('is-invalid');});
    form.addEventListener('submit',async event=>{
      event.preventDefault();clearErrors();
      const button=event.submitter||form.querySelector('[type="submit"]');
      if(message){message.className='px-3 pb-3 text-muted';message.textContent='در حال بررسی و ثبت اطلاعات...';}
      if(button)button.disabled=true;
      try{
        const selectedCount=form.querySelectorAll('.queue-item-select:checked').length;
        const selectedCountField=form.querySelector('[name="selected_item_count"]');
        if(selectedCountField)selectedCountField.value=String(selectedCount);
        const formData=new FormData(form);
        form.querySelectorAll('.queue-price-row').forEach(row=>{
          if(row.querySelector('.queue-item-select')?.checked)return;
          row.querySelectorAll('[name^="items["]').forEach(input=>formData.delete(input.name));
        });
        const response=await fetch(form.action,{method:'POST',body:formData,headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'},credentials:'same-origin'});
        const responseText=await response.text();
        let result;
        try{
          result=JSON.parse(responseText);
        }catch(parseError){
          const serverMessage=responseText.replace(/<[^>]*>/g,' ').replace(/\\s+/g,' ').trim();
          throw new Error(serverMessage||'پاسخ نامعتبر از سرور دریافت شد (HTTP '+response.status+').');
        }
        if(!response.ok||!result.success){
          const field=result.field||'form';
          if(field==='list'||field==='selection')document.getElementById('list-selection-search')?.classList.add('is-invalid');
          else if(field==='agreement')document.getElementById('queue-payment-agreement-options')?.classList.add('is-invalid');
          else if(field==='adjustment')form.querySelectorAll('.queue-adjustment-step input,.queue-adjustment-step select').forEach(el=>el.classList.add('is-invalid'));
          else if(field==='items')form.querySelectorAll('.queue-price-row input:not([type="hidden"])').forEach(el=>{if(el.closest('tr')?.querySelector('.queue-item-select')?.checked)el.classList.add('is-invalid');});
          throw new Error(result.message||'اطلاعات ارسالی معتبر نیست.');
        }
        if(message){message.className='px-3 pb-3 text-success';message.textContent=result.message||'ثبت با موفقیت انجام شد.';}
        form.querySelectorAll('.queue-item-select:checked').forEach(box=>box.closest('tr')?.classList.add('table-success'));
        resetFormSearchState();
      }catch(error){if(message){message.className='px-3 pb-3 text-danger';message.textContent=error.message||'خطا در ثبت اطلاعات.';}}
      finally{if(button)button.disabled=false;}
    });
  }
  function initQueuePricePreview(){
    const table=document.getElementById('queue-items-table');
    const stepsContainer=document.getElementById('queue-adjustment-steps');
    const addStepButton=document.getElementById('queue-add-adjustment-step');
    const searchInput=document.getElementById('queue-items-search');
    const searchCount=document.getElementById('queue-items-search-count');
    if(!table||!stepsContainer)return;
    const agreementOptions=Array.from(document.querySelectorAll('#queue-payment-agreement-options .queue-payment-agreement-option'));
    const productRows=Array.from(table.querySelectorAll('tbody .queue-price-row'));
    function normalizeProductSearch(value){
      return String(value||'').toLocaleLowerCase('fa')
        .replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)))
        .replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)))
        .replace(/[يى]/g,'ی').replace(/[ك]/g,'ک')
        .replace(/[\u200c\u200f\u200e]/g,'')
        .replace(/\s+/g,' ').trim();
    }
    function filterQueueProducts(){
      const query=normalizeProductSearch(searchInput?.value||'');
      let visible=0;
      productRows.forEach(function(row){
        const code=row.cells[1]?.textContent||row.dataset.productCode||'';
        const name=row.cells[2]?.textContent||'';
        const matches=!query||normalizeProductSearch(code+' '+name).includes(query);
        row.hidden=!matches;
        if(matches)visible++;
      });
      if(searchCount)searchCount.textContent=query
        ? visible+' مورد از '+productRows.length+' مورد نمایش داده می‌شود'
        : productRows.length+' کالا بارگذاری شده است.';
    }
    if(searchInput&&!searchInput._queueSearchBound){
      searchInput._queueSearchBound=true;
      searchInput.addEventListener('input',filterQueueProducts);
    }
    filterQueueProducts();
    const masterInquiryDate=document.getElementById('queue-master-inquiry-date');
    function syncInquiryDates(){
      if(!masterInquiryDate)return;
      table.querySelectorAll('.queue-price-row input[name$="[inquiry_date]"]').forEach(input=>{input.value=masterInquiryDate.value;});
    }
    if(masterInquiryDate){masterInquiryDate.addEventListener('input',syncInquiryDates);masterInquiryDate.addEventListener('change',syncInquiryDates);}
    function stepRows(){return Array.from(stepsContainer.querySelectorAll('.queue-adjustment-step'));}
    function renumberSteps(){
      stepRows().forEach(function(row,index){
        row.dataset.stepIndex=String(index);
        const label=row.querySelector('.form-label');
        if(label)label.textContent='مرحله '+(index+1);
        const type=row.querySelector('.queue-adjustment-type');
        const percent=row.querySelector('.queue-adjustment-percent');
        if(type)type.name='adjustment_steps['+index+'][type]';
        if(percent)percent.name='adjustment_steps['+index+'][percent]';
        const remove=row.querySelector('.queue-remove-adjustment-step');
        if(remove)remove.disabled=stepRows().length===1;
      });
      if(addStepButton)addStepButton.disabled=stepRows().length>=100;
    }
    function createStep(){
      const row=document.createElement('div');
      row.className='row g-2 align-items-end queue-adjustment-step';
      row.innerHTML='<div class="col-md-4"><label class="form-label"></label><select class="form-select queue-adjustment-type"><option value="increase">افزایش</option><option value="decrease">کاهش</option></select></div><div class="col-md-4"><label class="form-label">درصد</label><input class="form-control queue-adjustment-percent" type="number" min="0" step="any" inputmode="decimal" value="0" required></div><div class="col-md-2"><button type="button" class="btn btn-outline-danger queue-remove-adjustment-step">حذف مرحله</button></div>';
      stepsContainer.appendChild(row);
      renumberSteps();
      render();
    }
    if(addStepButton)addStepButton.addEventListener('click',function(){if(stepRows().length<100)createStep();});
    stepsContainer.addEventListener('click',function(event){
      const button=event.target.closest('.queue-remove-adjustment-step');
      if(!button||stepRows().length<=1)return;
      button.closest('.queue-adjustment-step')?.remove();
      renumberSteps();
      render();
    });
    function adjustmentSteps(){
      return stepRows().map(function(row){
        return {type:row.querySelector('.queue-adjustment-type')?.value==='decrease'?'decrease':'increase',
          percent:Math.max(0,Number.parseFloat(row.querySelector('.queue-adjustment-percent')?.value||'0')||0)};
      });
    }
    function money(value){return Number(value).toLocaleString('en-US',{maximumFractionDigits:6});}
    function render(targetRow){
      const rows=targetRow?[targetRow]:Array.from(table.querySelectorAll('.queue-price-row'));
      const steps=adjustmentSteps();
      rows.forEach(function(row){
        const check=row.querySelector('.queue-item-select');
        const priceInput=row.querySelector('.queue-saved-price');
        const finalCell=row.querySelector('.queue-final-price');
        const agreementCell=row.querySelector('.queue-agreement-title');
        const agreementTitles=agreementOptions.filter(option=>option.checked).map(option=>option.nextElementSibling?.textContent.trim()||'').filter(Boolean);
        if(agreementCell)agreementCell.textContent=agreementTitles.join('، ')||'—';
        if(!check?.checked){if(finalCell)finalCell.textContent='—';return;}
        const enteredPrice=priceInput?(window.PriceNumberFormat?window.PriceNumberFormat.normalize(priceInput.value):priceInput.value.trim()):'';
        if(enteredPrice===''||!Number.isFinite(Number(enteredPrice))){if(finalCell)finalCell.textContent='—';return;}
        let amount=Number(enteredPrice);
        steps.forEach(function(step){
          const factor=step.percent/100;
          amount=step.type==='decrease'?amount*(1-factor):amount*(1+factor);
        });
        if(finalCell)finalCell.textContent=Number.isFinite(amount)?money(amount):'—';
      });
    }
    window.renderQueuePricePreview=function(){render();};
    stepsContainer.addEventListener('input',function(){render();});
    stepsContainer.addEventListener('change',function(){render();});
    table.addEventListener('input',function(event){
      if(event.target.matches('.queue-saved-price'))render(event.target.closest('.queue-price-row'));
    });
    table.addEventListener('change',function(event){
      if(event.target.matches('.queue-saved-price'))render(event.target.closest('.queue-price-row'));
    });
    agreementOptions.forEach(function(option){option.addEventListener('change',function(){render();});});
    renumberSteps();
    render();
  }

  initQueuePricePreview();
  initQueueSaveInline();
  const WEEKDAYS=['ش','ی','د','س','چ','پ','ج'];
  function div(a,b){return Math.floor(a/b);}
  function mod(a,b){return ((a%b)+b)%b;}
  function jalaliToGregorian(jy,jm,jd){jy+=1595;let days=-355668+365*jy+div(jy,33)*8+div(mod(jy,33)+3,4)+jd+(jm<7?(jm-1)*31:(jm-7)*30+186);let gy=400*div(days,146097);days%=146097;if(days>36524){gy+=100*div(--days,36524);days%=36524;if(days>=365)days++;}gy+=4*div(days,1461);days%=1461;if(days>365){gy+=div(days-1,365);days=(days-1)%365;}return gregorianAdjust(gy,days+1);}
  function gregorianAdjust(gy,gd){const md=[31,28,31,30,31,30,31,31,30,31,30,31];const leap=(gy%4===0&&gy%100!==0)||gy%400===0;if(leap)md[1]=29;let gm=1,d=gd;for(let i=0;i<12;i++){if(d<=md[i]){gm=i+1;break;}d-=md[i];}return[gy,gm,d];}
  function gregorianToJalali(gy,gm,gd){const gdm=[0,31,59,90,120,151,181,212,243,273,304,334];let jy=gy<=1600?0:979;gy-=gy<=1600?621:1600;const gy2=gm>2?gy+1:gy;let days=365*gy+div(gy2+3,4)-div(gy2+99,100)+div(gy2+399,400)-80+gd+gdm[gm-1];jy+=33*div(days,12053);days%=12053;jy+=4*div(days,1461);days%=1461;if(days>365){jy+=div(days-1,365);days=(days-1)%365;}const jm=days<186?1+div(days,31):7+div(days-186,30);const jd=1+(days<186?mod(days,31):mod(days-186,30));return[jy,jm,jd];}
  function jalaliMonthLength(y,m){if(m<=6)return 31;if(m<=11)return 30;const a=jalaliToGregorian(y,12,1);const b=jalaliToGregorian(y+1,1,1);return Math.round((Date.UTC(b[0],b[1]-1,b[2])-Date.UTC(a[0],a[1]-1,a[2]))/86400000);}
  function normalizeDigits(value){return String(value||'').replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));}
  function parseJalali(value){const m=normalizeDigits(value).trim().match(/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/);if(!m)return null;const y=+m[1],mo=+m[2],d=+m[3];if(y<1||mo<1||mo>12||d<1||d>jalaliMonthLength(y,mo))return null;return[y,mo,d];}
  function formatJalali(y,m,d){return y+'/'+String(m).padStart(2,'0')+'/'+String(d).padStart(2,'0');}
  function todayJalali(){const n=new Date();return gregorianToJalali(n.getFullYear(),n.getMonth()+1,n.getDate());}
  function buildPicker(input){
    if(input._jalaliPicker)return input._jalaliPicker;
    const box=document.createElement('div');box.className='jalali-picker';box.dir='rtl';box.innerHTML='<div class="jalali-picker-head"><button type="button" class="jalali-prev" aria-label="ماه قبل">‹</button><button type="button" class="jalali-title"></button><button type="button" class="jalali-next" aria-label="ماه بعد">›</button></div><div class="jalali-weekdays"></div><div class="jalali-days"></div><div class="jalali-picker-foot"><button type="button" class="jalali-today">امروز</button><button type="button" class="jalali-close">بستن</button></div>';document.body.appendChild(box);
    const state={...((parseJalali(input.value))||todayJalali())};state.y=state[0];state.m=state[1];state.d=state[2];
    const weekdays=box.querySelector('.jalali-weekdays');WEEKDAYS.forEach(w=>{const e=document.createElement('span');e.textContent=w;weekdays.appendChild(e);});
    function position(){const r=input.getBoundingClientRect();box.style.top=(window.scrollY+r.bottom+6)+'px';box.style.left=Math.max(8,Math.min(window.scrollX+r.left,window.scrollX+document.documentElement.clientWidth-box.offsetWidth-8))+'px';}
    function render(){box.querySelector('.jalali-title').textContent=JALALI_MONTHS[state.m-1]+' '+state.y;const days=box.querySelector('.jalali-days');days.innerHTML='';const first=jalaliToGregorian(state.y,state.m,1);const jsDay=new Date(first[0],first[1]-1,first[2]).getDay();const offset=(jsDay+1)%7;for(let i=0;i<offset;i++)days.appendChild(document.createElement('span'));const len=jalaliMonthLength(state.y,state.m);for(let d=1;d<=len;d++){const b=document.createElement('button');b.type='button';b.textContent=String(d);if(d===state.d)b.className='selected';b.addEventListener('click',()=>{input.value=formatJalali(state.y,state.m,d);input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));box.classList.remove('show');});days.appendChild(b);}}
    box.querySelector('.jalali-prev').addEventListener('click',()=>{state.m--;if(state.m<1){state.m=12;state.y--;}state.d=Math.min(state.d,jalaliMonthLength(state.y,state.m));render();});box.querySelector('.jalali-next').addEventListener('click',()=>{state.m++;if(state.m>12){state.m=1;state.y++;}state.d=Math.min(state.d,jalaliMonthLength(state.y,state.m));render();});box.querySelector('.jalali-today').addEventListener('click',()=>{const t=todayJalali();state.y=t[0];state.m=t[1];state.d=t[2];input.value=formatJalali(...t);input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));render();});box.querySelector('.jalali-close').addEventListener('click',()=>box.classList.remove('show'));
    input.addEventListener('focus',()=>{const v=parseJalali(input.value)||todayJalali();state.y=v[0];state.m=v[1];state.d=v[2];render();box.classList.add('show');position();});input.addEventListener('click',()=>{const v=parseJalali(input.value)||todayJalali();state.y=v[0];state.m=v[1];state.d=v[2];render();box.classList.add('show');position();});input.addEventListener('keydown',e=>{if(e.key==='Escape')box.classList.remove('show');});window.addEventListener('resize',()=>{if(box.classList.contains('show'))position();});window.addEventListener('scroll',()=>{if(box.classList.contains('show'))position();},true);input._jalaliPicker=box;return box;
  }
  function initJalaliPickers(){document.querySelectorAll('[data-jalali-picker="true"]').forEach(input=>{if(!input._jalaliPicker)buildPicker(input);input.setAttribute('autocomplete','off');});}
  document.addEventListener('click',e=>{document.querySelectorAll('.jalali-picker.show').forEach(box=>{if(!box.contains(e.target)&&box!==e.target._jalaliPicker)box.classList.remove('show');});});
  initJalaliPickers();setTimeout(initJalaliPickers,300);setTimeout(initJalaliPickers,1000);
  jQuery('#filter').on('submit',function(e){e.preventDefault();const q=jQuery('#q').val();const statusFilter=jQuery('#status-filter').val()||'all';window.location.href='/pricing/public/prices/list?q='+encodeURIComponent(q)+'&status_filter='+encodeURIComponent(statusFilter);});
  const statusFilter=document.getElementById('status-filter');if(statusFilter)statusFilter.addEventListener('change',function(){document.getElementById('filter')?.requestSubmit();});
  function initPriceActionRows(){document.querySelectorAll('.price-action-row[data-href]').forEach(function(row){if(row._priceActionBound)return;row._priceActionBound=true;row.addEventListener('dblclick',function(event){if(event.target.closest('a,button,input,form,select,textarea'))return;window.location.href=row.dataset.href;});});}
  function initPriceForm(){const form=document.getElementById('price-form');if(!form||form._priceValidationBound)return;form._priceValidationBound=true;form.addEventListener('submit',function(event){const required=Number(form.dataset.requiredSources||0);let filled=0;for(let i=0;i<3;i++){const source=form.querySelector('[name="prices['+i+'][source]"]');const price=form.querySelector('[name="prices['+i+'][price]"]');const unit=form.querySelector('[name="prices['+i+'][unit_id]"]');const date=form.querySelector('[name="prices['+i+'][inquiry_date]"]');const hasAny=(source?.value||'').trim()!==''||(price?.value||'').trim()!==''||(unit?.value||'0')!=='0'||(date?.value||'').trim()!=='';if(hasAny)filled++;}if(filled<required){event.preventDefault();alert('برای این وضعیت حداقل '+required+' قیمت جدید بازار باید ثبت شود.');}});}
  function initPaymentAgreementDropdowns(){
    document.querySelectorAll('.payment-agreement-dropdown').forEach(function(dropdown){
      if(dropdown._paymentAgreementDropdownBound)return;
      dropdown._paymentAgreementDropdownBound=true;
      const summary=dropdown.querySelector('.payment-agreement-summary');
      const checkboxes=Array.from(dropdown.querySelectorAll('input[type="checkbox"]'));
      function updateSummary(){
        const selected=checkboxes.filter(box=>box.checked);
        if(!summary)return;
        if(!selected.length){summary.textContent='انتخاب توافق پرداخت';return;}
        if(selected.length===1){
          const label=dropdown.querySelector('label[for="'+selected[0].id+'"]');
          summary.textContent=label?label.textContent.trim():'۱ توافق انتخاب شد';
          return;
        }
        summary.textContent=selected.length+' توافق انتخاب شد';
      }
      checkboxes.forEach(function(box){box.addEventListener('change',updateSummary);});
      updateSummary();
    });
  }
  function initLoadedOptionSearch(){
    document.querySelectorAll('select[data-searchable-loaded-select]').forEach(function(select){
      if(select._loadedOptionSearchBound)return;
      select._loadedOptionSearchBound=true;
      const form=select.form;
      const options=Array.from(select.options).filter(function(option){return option.value!=='';}).map(function(option){return {value:option.value,label:option.textContent.trim()};});
      const wrapper=document.createElement('div');
      wrapper.className='loaded-select-search position-relative';
      const input=document.createElement('input');
      input.type='search';
      input.id=select.id+'-search';
      input.className='form-control';
      input.autocomplete='off';
      const defaultPlaceholder=select.dataset.searchPlaceholder||'برای جستجو تایپ کنید...';
      input.placeholder=defaultPlaceholder;
      input.setAttribute('role','combobox');
      input.setAttribute('aria-autocomplete','list');
      input.setAttribute('aria-expanded','false');
      input.setAttribute('aria-controls',select.id+'-options');
      const menu=document.createElement('div');
      menu.id=select.id+'-options';
      menu.className='loaded-select-search-menu';
      menu.setAttribute('role','listbox');
      menu.hidden=true;
      const feedback=document.createElement('div');
      feedback.className='loaded-select-search-error text-danger small mt-1';
      feedback.setAttribute('role','alert');
      feedback.hidden=true;
      wrapper.append(input,menu,feedback);
      select.insertAdjacentElement('afterend',wrapper);
      select.hidden=true;
      const label=Array.from(document.querySelectorAll('label[for]')).find(function(item){return item.htmlFor===select.id;});
      if(label)label.htmlFor=input.id;
      let visibleOptions=[];
      let activeIndex=-1;
      function normalize(value){
        return String(value||'').toLocaleLowerCase('fa')
          .replace(/[يى]/g,'ی').replace(/[ك]/g,'ک')
          .replace(/[\u200c\u200f\u200e]/g,'')
          .replace(/\s+/g,' ').trim();
      }
      function syncIdleInput(){
        input.value='';
        const selected=options.find(function(option){return option.value===select.value;});
        input.placeholder=selected?selected.label:defaultPlaceholder;
      }
      function closeMenu(){
        menu.hidden=true;
        input.setAttribute('aria-expanded','false');
        activeIndex=-1;
        syncIdleInput();
        showError('');
      }
      function showError(message){
        feedback.textContent=message;
        feedback.hidden=!message;
        input.classList.toggle('is-invalid',!!message);
        input.setAttribute('aria-invalid',message?'true':'false');
      }
      function choose(option){
        if(!option)return;
        select.value=option.value;
        closeMenu();
        select.dispatchEvent(new Event('change',{bubbles:true}));
      }
      function highlight(){
        const items=Array.from(menu.querySelectorAll('[role="option"]'));
        items.forEach(function(item,index){
          item.classList.toggle('active',index===activeIndex);
          item.setAttribute('aria-selected',index===activeIndex?'true':'false');
        });
        if(items[activeIndex])items[activeIndex].scrollIntoView({block:'nearest'});
      }
      function render(){
        const query=normalize(input.value);
        visibleOptions=options.filter(function(option){return !query||normalize(option.label).includes(query);});
        menu.replaceChildren();
        activeIndex=-1;
        if(!visibleOptions.length){
          const empty=document.createElement('div');
          empty.className='dropdown-item-text text-muted small';
          empty.textContent='موردی مطابق عبارت جستجو پیدا نشد.';
          menu.appendChild(empty);
        }else{
          visibleOptions.forEach(function(option,index){
            const item=document.createElement('button');
            item.type='button';
            item.className='dropdown-item text-start';
            item.setAttribute('role','option');
            item.setAttribute('aria-selected','false');
            item.textContent=option.label;
            item.addEventListener('mousedown',function(event){event.preventDefault();});
            item.addEventListener('click',function(){choose(option);});
            menu.appendChild(item);
          });
        }
        menu.hidden=false;
        input.setAttribute('aria-expanded','true');
      }
      input.addEventListener('focus',function(){
        input.value='';
        input.placeholder=defaultPlaceholder;
        showError('');
        render();
      });
      input.addEventListener('input',function(){
        select.value='';
        showError('');
        render();
      });
      input.addEventListener('keydown',function(event){
        if(event.key==='ArrowDown'||event.key==='ArrowUp'){
          event.preventDefault();
          if(menu.hidden)render();
          if(visibleOptions.length){
            const delta=event.key==='ArrowDown'?1:-1;
            activeIndex=(activeIndex+delta+visibleOptions.length)%visibleOptions.length;
            highlight();
          }
        }else if(event.key==='Enter'){
          if(menu.hidden)return;
          event.preventDefault();
          if(activeIndex>=0){choose(visibleOptions[activeIndex]);return;}
          const query=normalize(input.value);
          const exact=options.filter(function(option){return normalize(option.label)===query;});
          if(exact.length===1){choose(exact[0]);return;}
          showError(exact.length>1?'چند گزینه با این نام وجود دارد؛ لطفاً مورد صحیح را از فهرست انتخاب کنید.':'لطفاً یکی از گزینه‌های موجود در فهرست را انتخاب کنید.');
        }else if(event.key==='Escape'){
          closeMenu();
        }
      });
      document.addEventListener('click',function(event){
        if(!wrapper.contains(event.target))closeMenu();
      });
      if(select.value){
        const selected=options.find(function(option){return option.value===select.value;});
        if(selected)input.placeholder=selected.label;
      }
      if(form){
        form.addEventListener('submit',function(event){
          const selected=options.find(function(option){return option.value===select.value;});
          if(!selected){
            event.preventDefault();
            select.value='';
            showError('نام واردشده معتبر نیست؛ لطفاً شرکت یا لیست موردنظر را از گزینه‌های پیشنهادی انتخاب کنید.');
            input.focus();
          }
        });
      }
    });
  }
  function initCompanyItemsSearch(){
    const input=document.getElementById('company-items-search');
    const table=document.getElementById('company-items-table');
    const count=document.getElementById('company-items-search-count');
    if(!input||!table||input._companySearchBound)return;
    input._companySearchBound=true;
    const rows=Array.from(table.querySelectorAll('tbody .company-item-row'));
    function normalize(value){return String(value||'').toLocaleLowerCase('fa').replace(/[ي]/g,'ی').replace(/[ك]/g,'ک').replace(/\\s+/g,' ').trim();}
    function filter(){
      const query=normalize(input.value);
      let visible=0;
      rows.forEach(function(row){
        const matches=!query||normalize(row.textContent).includes(query);
        row.hidden=!matches;
        if(matches)visible++;
      });
      if(count)count.textContent=query?(visible+' مورد از '+rows.length+' مورد نمایش داده می‌شود'+(visible===0?'؛ موردی پیدا نشد.':'')):(rows.length+' مورد بارگذاری شده است.');
    }
    input.addEventListener('input',filter);
    filter();
  }
  function initCompanyBulkSave(){const form=document.getElementById('company-bulk-price-form');const table=document.getElementById('company-items-table');if(!form||!table||form._companyBulkBound)return;form._companyBulkBound=true;const selectAll=document.getElementById('company-select-all');const rows=Array.from(table.querySelectorAll('tbody .company-item-row'));function syncMaster(){if(!selectAll)return;const boxes=rows.map(row=>row.querySelector('.company-item-select')).filter(Boolean);selectAll.checked=boxes.length>0&&boxes.every(box=>box.checked);selectAll.indeterminate=boxes.some(box=>box.checked)&&!selectAll.checked;}if(selectAll)selectAll.addEventListener('change',function(){rows.forEach(row=>{const box=row.querySelector('.company-item-select');if(box)box.checked=selectAll.checked;});selectAll.indeterminate=false;});table.addEventListener('change',function(event){if(event.target.classList.contains('company-item-select'))syncMaster();});form.addEventListener('submit',async function(event){event.preventDefault();const selected=rows.filter(row=>row.querySelector('.company-item-select')?.checked);const agreements=Array.from(form.querySelectorAll('.company-payment-agreement-option:checked')).map(box=>box.value);const message=document.getElementById('company-bulk-message');const button=document.getElementById('company-bulk-save');if(!selected.length){selectAll?.classList.add('is-invalid');message.className='small text-danger';message.textContent='حداقل یک کالا را انتخاب کنید.';return;}if(!agreements.length){document.getElementById('company-payment-agreement-options')?.classList.add('is-invalid');form.querySelector('.company-payment-agreement-option')?.focus();message.className='small text-danger';message.textContent='حداقل یک توافق پرداخت را انتخاب کنید.';return;}const items={};for(const row of selected){const price=row.querySelector('.company-final-price');const amount=window.PriceNumberFormat?window.PriceNumberFormat.normalize(price?.value||''):(price?.value||'').trim();if(!amount||!Number.isFinite(Number(amount))||Number(amount)<=0){price?.classList.add('is-invalid');price?.focus();message.className='small text-danger';message.textContent='برای کالای '+row.dataset.productCode+' مبلغ معتبر وارد کنید.';return;}items[row.dataset.productCode]=amount;}const body=new URLSearchParams({_csrf:document.getElementById('company-row-csrf')?.value||'',company_code:document.getElementById('company-row-code')?.value||''});agreements.forEach(id=>body.append('payment_agreement_ids[]',id));Object.entries(items).forEach(([code,price])=>body.append('items['+code+']',price));button.disabled=true;message.textContent='در حال ثبت '+selected.length+' کالا برای '+agreements.length+' توافق پرداخت…';try{const response=await fetch('/pricing/public/products/bulk-save-row',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8','X-Requested-With':'XMLHttpRequest'},body:body.toString(),credentials:'same-origin'});const result=await response.json();if(!response.ok||!result.success)throw new Error(result.message||'ثبت گروهی انجام نشد.');selected.forEach(row=>row.classList.add('table-success'));message.textContent=result.product_count+' کالا با '+result.agreement_count+' توافق پرداخت ثبت شد ('+result.insert_count+' ثبت).';resetFormSearchState();}catch(error){const text=error.message||'خطا در ثبت گروهی';message.textContent=text;message.className='small text-danger';const companySearch=document.getElementById('company-list-search');const agreementBox=document.getElementById('company-payment-agreement-options');if(text.includes('شرکت')||text.includes('نامعتبر'))companySearch?.classList.add('is-invalid');else if(text.includes('توافق'))agreementBox?.classList.add('is-invalid');else{const invalidRow=selected.find(row=>{const price=row.querySelector('.company-final-price');const amount=window.PriceNumberFormat?window.PriceNumberFormat.normalize(price?.value||''):(price?.value||'').trim();return !amount||!Number.isFinite(Number(amount))||Number(amount)<=0;});invalidRow?.querySelector('.company-final-price')?.classList.add('is-invalid');}}finally{button.disabled=false;}});}
  document.addEventListener('change',function(event){if(event.target.matches('.company-payment-agreement-option'))document.getElementById('company-payment-agreement-options')?.classList.remove('is-invalid');if(event.target.matches('.company-item-select'))document.getElementById('company-select-all')?.classList.remove('is-invalid');});
  document.addEventListener('input',function(event){if(event.target.matches('.company-final-price'))event.target.classList.remove('is-invalid');});
  initLoadedOptionSearch();initPaymentAgreementDropdowns();initCompanyItemsSearch();initCompanyBulkSave();initPriceActionRows();initPriceForm();

  function resetFormSearchState(){
    document.querySelectorAll('select[data-searchable-loaded-select]').forEach(function(select){
      const wrapper=select.nextElementSibling;
      const input=wrapper?.querySelector('input[type="search"]');
      if(!input)return;
      input.value='';
      const selected=Array.from(select.options).find(function(option){return option.value===select.value;});
      input.placeholder=select.dataset.searchPlaceholder||'برای جستجو تایپ کنید...';
      const menu=wrapper.querySelector('.loaded-select-search-menu');
      if(menu)menu.hidden=true;
      input.setAttribute('aria-expanded','false');
      input.classList.remove('is-invalid');
      input.setAttribute('aria-invalid','false');
      const feedback=wrapper.querySelector('.loaded-select-search-error');
      if(feedback){feedback.textContent='';feedback.hidden=true;}
    });

    const itemSearch=document.getElementById('company-items-search');
    const itemTable=document.getElementById('company-items-table');
    if(itemSearch&&itemTable){
      itemSearch.value='';
      const rows=Array.from(itemTable.querySelectorAll('tbody .company-item-row'));
      rows.forEach(function(row){row.hidden=false;});
      const count=document.getElementById('company-items-search-count');
      if(count)count.textContent=rows.length+' مورد بارگذاری شده است.';
    }
  }
  // Search text is transient UI state: clear it on successful saves and when the page is left/restored.
  // Do not reset form fields here; failed submissions must retain all entered data.
  window.addEventListener('pagehide',resetFormSearchState);
  window.addEventListener('pageshow',resetFormSearchState);

  function initPriceApprovals(){
    const form=document.getElementById('approval-decision-form');
    const selectAll=document.getElementById('approval-select-all');
    const exportButton=document.getElementById('approval-export-btn');
    const messageBox=document.getElementById('approval-message');
    if(!form&&!selectAll&&!exportButton)return;
    function showMessage(message,success){
      if(!messageBox)return;
      messageBox.textContent=message||(success?'عملیات انجام شد.':'خطایی رخ داد.');
      messageBox.className='alert mb-3 '+(success?'alert-success':'alert-danger');
      messageBox.hidden=false;
      messageBox.scrollIntoView({behavior:'smooth',block:'nearest'});
    }
    function groups(){
      return Array.from(form?.querySelectorAll('.approval-select-group')||[]).filter(box=>!box.disabled);
    }
    function syncGroup(groupBox){
      const row=groupBox.closest('tr');
      if(!row)return;
      row.querySelectorAll('.approval-record-id').forEach(input=>{input.disabled=!groupBox.checked;});
    }
    function syncMaster(){
      if(!selectAll)return;
      const all=groups();
      const checked=all.filter(box=>box.checked).length;
      selectAll.checked=all.length>0&&checked===all.length;
      selectAll.indeterminate=checked>0&&checked<all.length;
    }
    if(selectAll&&!selectAll._approvalBound){
      selectAll._approvalBound=true;
      selectAll.addEventListener('change',function(){
        const all=groups();
        const shouldSelectAll=!all.some(box=>box.checked);
        selectAll.indeterminate=false;
        all.forEach(box=>{
          box.checked=shouldSelectAll;
          syncGroup(box);
        });
        syncMaster();
      });
    }
    if(form&&!form._approvalBound){
      form._approvalBound=true;
      form.addEventListener('change',function(event){
        if(event.target.classList.contains('approval-select-group')){
          syncGroup(event.target);
          syncMaster();
        }
      });
      form.addEventListener('submit',async function(event){
        event.preventDefault();
        const button=event.submitter;
        if(!button)return;
        if(!groups().some(box=>box.checked)){
          showMessage('ابتدا حداقل یک گروه قیمت را انتخاب کنید.',false);
          return;
        }
        if(!window.confirm(button.value==='approve'?'گروه‌های انتخاب‌شده تأیید شوند؟':'گروه‌های انتخاب‌شده رد شوند؟'))return;
        const data=new FormData(form);
        data.set('decision',button.value);
        button.disabled=true;
        try{
          const response=await fetch(form.action,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}});
          const type=(response.headers.get('content-type')||'').toLowerCase();
          let result={};
          if(type.includes('application/json'))result=await response.json();
          else{const text=await response.text();throw new Error(text.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim()||'پاسخ نامعتبر از سرور دریافت شد.');}
          if(!response.ok||result.ok===false)throw new Error(result.message||'ثبت تصمیم انجام نشد.');
          showMessage(result.message||'تصمیم ثبت شد.',true);
          window.setTimeout(()=>window.location.reload(),700);
        }catch(error){showMessage(error.message||'خطا در ارتباط با سرور.',false);}
        finally{button.disabled=false;}
      });
    }
    if(exportButton&&!exportButton._approvalBound){
      exportButton._approvalBound=true;
      exportButton.addEventListener('click',async function(){
        exportButton.disabled=true;
        try{
          const response=await fetch('/pricing/public/prices/approvals/export',{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/vnd.ms-excel, application/json'}});
          const type=(response.headers.get('content-type')||'').toLowerCase();
          if(!response.ok||type.includes('application/json')||type.includes('text/html')){
            const text=await response.text();
            let message=text.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim();
            try{const json=JSON.parse(text);message=json.message||message;}catch(ignore){}
            throw new Error(message||'فایل اکسل از سرور دریافت نشد.');
          }
          const blob=await response.blob();
          if(blob.size===0)throw new Error('فایل خروجی خالی است.');
          const url=URL.createObjectURL(blob);
          const link=document.createElement('a');
          link.href=url;link.download='approved-market-prices.xls';
          document.body.appendChild(link);link.click();link.remove();
          window.setTimeout(()=>URL.revokeObjectURL(url),1000);
          showMessage('خروجی اکسل دریافت شد.',true);
        }catch(error){showMessage(error.message||'خطا در دریافت خروجی اکسل.',false);}
        finally{exportButton.disabled=false;}
      });
    }
    groups().forEach(syncGroup);
    syncMaster();
  }

  initPriceApprovals();
});