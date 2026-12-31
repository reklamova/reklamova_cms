(() => {
  'use strict';
  const one = (selector, root=document) => root.querySelector(selector);
  const all = (selector, root=document) => Array.from(root.querySelectorAll(selector));
  const el = (tag, text='', cls='') => {
    const node=document.createElement(tag);
    if (text) node.textContent=text;
    if (cls) node.className=cls;
    return node;
  };
  function button(text, fn, cls='secondary') {
    const b=el('button',text,cls);
    b.type='button';
    b.addEventListener('click',fn);
    return b;
  }
  function dialog(title) {
    const d=el('dialog','','rkv-dialog');
    const header=el('header');
    header.append(el('h2',title),button('Zamknij',()=>d.close()));
    d.append(header);
    document.body.append(d);
    d.addEventListener('close',()=>d.remove());
    return d;
  }
  const token=one('.logout [name="_csrf"]') || one('input[name="_csrf"]');
  const mediaAccess=document.body.dataset.mediaAccess==='1' && token;
  const pathOK=p=>/^\/(?!\/)[^\\?#]+\.(?:png|webp|gif|jpe?g|avif)$/i.test(p);
  const thumb=(path,alt='')=>{
    const i=el('img');
    i.alt=alt;
    i.loading='lazy';
    // Okno wyboru ładuje małe wersje, nie oryginały z aparatu.
    if(pathOK(path)) i.src=/^\/(uploads|assets)\/[^%]+\.(jpe?g|png|webp)$/i.test(path) ? '/admin/thumb?w=480&src='+encodeURIComponent(path) : path;
    return i;
  };
  let maxBytes=Number(one('form[data-uploads]')?.dataset.maxBytes||0);
  async function sendFiles(files, output, done) {
    const failures=[];
    let count=0;
    for(const file of files) {
      output.textContent='Wgrywanie '+(++count)+' z '+files.length+' · '+file.name;
      if(maxBytes>0 && file.size>maxBytes){
        failures.push(file.name+' — plik przekracza dozwolony rozmiar.');
        continue;
      }
      const data=new FormData();
      data.set('_csrf',token.value);
      data.set('upload',file);
      try {
        const response=await fetch('/admin/media?format=json',{method:'POST',body:data});
        const payload=await response.json();
        if (!response.ok || !payload.items?.length) throw Error(payload.error || 'Nie udało się dodać pliku.');
        done(payload.items[0]);
      } catch(error) {
        failures.push(file.name+' — '+(error instanceof SyntaxError ? 'Sprawdź limit pliku i sesję.':error.message));
      }
    }
    output.textContent='Dodano '+(count-failures.length)+' z '+count+'. '+failures.join(' ');
    return failures.length===0;
  }
  function drop(label, input, upload) {
    ['dragover','dragleave','drop'].forEach(name=>label.addEventListener(name,e=>{
      e.preventDefault();
      label.classList.toggle('is-over',name==='dragover');
      if (name==='drop' && e.dataTransfer.files.length) upload(Array.from(e.dataTransfer.files));
    }));
    input.addEventListener('change',()=>{ if (input.files.length) upload(Array.from(input.files)); });
  }
  const uploads=one('form[data-uploads]');
  if(uploads && token) {
    const input=one('[type=file]',uploads);
    // Wgrywanie zaczyna się zaraz po wyborze plików.
    one('button',uploads).hidden=true;
    let busy=false;
    const run=async files=>{
      if(busy) return;
      busy=true;
      input.disabled=one('button',uploads).disabled=true;
      const ok=await sendFiles(files,one('output',uploads),()=>{});
      busy=false;
      input.disabled=one('button',uploads).disabled=false;
      input.value='';
      if(ok) location.assign('/admin/media?saved=1');
    };
    drop(one('label',uploads),input,run);
    uploads.addEventListener('submit',e=>{ e.preventDefault();run(Array.from(input.files)); });
  }
  one('[data-archive]')?.addEventListener('click',e=>{
    if(!confirm('Zmienić widoczność pliku w bibliotece? Opublikowane strony zachowają zdjęcie.')) e.preventDefault();
  });
  const pdfOK=p=>/^\/(?!\/)[^\\?#]+\.pdf$/i.test(p);
  function choose(onPick, many=false, docs=false) {
    const ok=docs?pdfOK:pathOK;
    const d=dialog(docs?'Dodaj dokumenty PDF':many?'Dodaj zdjęcia do galerii':'Wybierz zdjęcie');
    const find=el('input');
    find.type='search';
    find.placeholder='Szukaj po nazwie lub opisie';
    find.setAttribute('aria-label',docs?'Szukaj dokumentu':'Szukaj zdjęcia');
    const label=el('label',docs?'Przeciągnij pliki PDF lub wybierz z dysku':'Przeciągnij zdjęcia lub wybierz z dysku','rkv-drop');
    const input=el('input');
    input.type='file';input.multiple=many;input.accept=docs?'.pdf':'.png,.jpg,.jpeg,.webp,.gif,.avif';
    const limit=el('small');
    limit.dataset.mediaLimit='';
    label.append(input,limit);
    const msg=el('output'), grid=el('div','','rkv-cards'), foot=el('footer','','actions');
    msg.setAttribute('aria-live','polite');
    let page=1,request=0,timer;
    const picked=new Map();
    const use=(item)=>{
      onPick(item.path,item.alt || '',item.filename || '');
      if(!many) d.close();
    };
    async function load() {
      const current=++request;
      grid.replaceChildren(el('p','Ładowanie…'));
      try{
        const res=await fetch('/admin/media?format=json&type='+(docs?'files':'images')+'&page='+page+'&q='+encodeURIComponent(find.value));
        const data=await res.json();
        if (!res.ok || !data.items) throw Error();
        if (current!==request) return;
        maxBytes=Number(data.maxBytes||0);
        limit.textContent=data.limitLabel||'';
        grid.replaceChildren();
        for(const item of data.items) {
          if (!ok(item.path)) continue;
          const card=button('',()=>{
            if(!many) { use(item); return; }
            if(picked.has(item.path)) picked.delete(item.path); else picked.set(item.path,item);
            card.setAttribute('aria-pressed',String(picked.has(item.path)));
            updateFooter();
          },'rkv-file');
          card.append(docs?el('span','PDF'):thumb(item.path,item.alt||''),el('b',item.filename));
          card.setAttribute('aria-pressed',String(picked.has(item.path)));
          grid.append(card);
        }
        if(!grid.childElementCount) grid.append(el('p',docs?'Nie znaleziono dokumentów.':'Nie znaleziono zdjęć.'));
        function updateFooter(){
          foot.replaceChildren();
          if(page>1) foot.append(button('Wstecz',()=>{page--;load();}));
          foot.append(el('span',data.page+' / '+data.pages));
          if(page<data.pages) foot.append(button('Dalej',()=>{page++;load();}));
          if(many) foot.append(button('Dodaj wybrane ('+picked.size+')',()=>{picked.forEach(use);d.close();},''));
        }
        updateFooter();
      } catch { grid.replaceChildren(el('p','Nie można otworzyć biblioteki. Sprawdź połączenie i logowanie.')); }
    }
    drop(label,input,async files=>{
      if(input.disabled) return;
      input.disabled=true;
      const sent=await sendFiles(many ? files : files.slice(0,1),msg,item=>{
        if(!ok(item.path)) return;
        if(many) picked.set(item.path,item); else use(item);
      });
      input.disabled=false;
      input.value='';
      if(d.open) { if(sent) {page=1;find.value='';} await load(); }
    });
    find.addEventListener('input',()=>{clearTimeout(timer); timer=setTimeout(()=>{page=1;load();},220);});
    d.append(find,label,msg,grid,foot); d.showModal();find.focus();load();
  }
  function changed(field) {field.dispatchEvent(new Event('input',{bubbles:true}));field.dispatchEvent(new Event('change',{bubbles:true}));}
  function single(field) {
    if(field.dataset.enhanced || field.closest('[data-media-picker],.rkv-choice')) return;
    field.dataset.enhanced='1';
    const wrap=el('div','','rkv-choice');
    const paint=()=>{
      wrap.replaceChildren();
      if(pathOK(field.value)) wrap.append(thumb(field.value,'Wybrane zdjęcie'));
      else if(field.value) wrap.append(el('small','Obecny plik'));
      wrap.append(button(field.value?'Zmień zdjęcie':'Wybierz zdjęcie',()=>choose(apply)));
      if(field.value && !field.required) wrap.append(button('Odłącz',()=>apply('')));
    };
    function apply(path){
      if(field.tagName==='SELECT' && !Array.from(field.options).some(o=>o.value===path)) field.add(new Option(path.split('/').pop(),path));
      field.value=path;
      changed(field);paint();
    }
    field.hidden=true;field.after(wrap);paint();
  }
  function gallery(field) {
    if(field.dataset.enhanced) return;
    field.dataset.enhanced='1';field.hidden=true;
    const wrap=el('div','','rkv-gallery');
    field.after(wrap);
    const paths=field.value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean);
    let dragging=null;
    function move(from,to){
      if(from==null || from===to || to<0 || to>=paths.length) return;
      paths.splice(to,0,paths.splice(from,1)[0]); sync();
    }
    function sync(){
      field.value=paths.join('\n'); changed(field);paint();
    }
    function paint(){
      wrap.replaceChildren();
      paths.forEach((path,index)=>{
        const card=el('div','','rkv-slide');card.draggable=true;
        card.addEventListener('dragstart',e=>{dragging=index;e.dataTransfer.setData('text/plain',String(index));});
        card.addEventListener('dragover',e=>e.preventDefault());
        card.addEventListener('drop',e=>{e.preventDefault(); move(dragging,index);dragging=null;});
        card.addEventListener('dragend',()=>{dragging=null;});
        card.append(thumb(path,'Zdjęcie '+(index+1)));
        for(const [text,fn,label] of [['←',()=>move(index,index-1),'Przesuń wcześniej'],['→',()=>move(index,index+1),'Przesuń później'],['Usuń',()=>{paths.splice(index,1);sync();},'Usuń z galerii']]){
          const b=button(text,fn);b.setAttribute('aria-label',label+' — zdjęcie '+(index+1));card.append(b);
        }
        wrap.append(card);
      });
      wrap.append(button('Dodaj zdjęcia',()=>choose(path=>{if(!paths.includes(path)){paths.push(path);sync();}},true)));
    }
    paint();
  }
  function documents(field) {
    if(field.dataset.enhanced) return;
    field.dataset.enhanced='1';field.hidden=true;
    const wrap=el('div','','rkv-docs');
    field.after(wrap);
    const paths=field.value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean), names=new Map();
    const sync=()=>{field.value=paths.join('\n');changed(field);paint();};
    const label=path=>{try{return decodeURIComponent(path.split('/').pop());}catch{return path;}};
    function paint(){
      wrap.replaceChildren();
      paths.forEach((path,index)=>{
        const row=el('div','','rkv-doc'), link=el('a',names.get(path)||label(path));
        if(/^(?:https?:\/\/|\/(?!\/))/i.test(path)) {link.href=path;link.target='_blank';link.rel='noopener';}
        const remove=button('Usuń',()=>{paths.splice(index,1);sync();});
        remove.setAttribute('aria-label','Usuń dokument '+link.textContent);
        row.append(link,remove);wrap.append(row);
      });
      wrap.append(button('Dodaj PDF',()=>choose((path,alt,name)=>{if(!paths.includes(path)){names.set(path,name);paths.push(path);sync();}},true,true)));
    }
    paint();
  }
  // Odnośnik w zwykłym polu tekstowym zapisuje się jako [tekst](adres).
  function links(field) {
    if(field.dataset.linked) return;
    field.dataset.linked='1';
    const open=button('Wstaw odnośnik',()=>{
      const from=field.selectionStart, to=field.selectionEnd;
      const d=dialog('Wstaw odnośnik'), form=el('form'), text=el('input'), url=el('input'), msg=el('p','','error');
      form.noValidate=true;msg.hidden=true;msg.setAttribute('role','alert');
      text.value=field.value.slice(from,to).replace(/[\[\]\r\n]+/g,' ').trim();url.placeholder='np. /kontakt albo https://…';
      for(const [caption,input] of [['Tekst odnośnika',text],['Adres strony',url]]){const l=el('label',caption);l.append(input);form.append(l);}
      const save=el('button','Wstaw');form.append(msg,save);
      form.addEventListener('submit',e=>{
        e.preventDefault();e.stopPropagation();
        const caption=text.value.replace(/[\[\]\r\n]+/g,' ').trim();
        let address=url.value.trim();
        if(/^www\./i.test(address)) address='https://'+address;
        address=address.replace(/\(/g,'%28').replace(/\)/g,'%29').replace(/\s/g,'%20');
        if(!caption || !/^(?:https?:\/\/[^/]|\/(?!\/))/i.test(address)){
          msg.textContent=caption?'Adres musi zaczynać się od https:// albo od /.':'Wpisz tekst odnośnika.';msg.hidden=false;return;
        }
        field.setRangeText('['+caption+']('+address+')',from,to,'end');changed(field);d.close();field.focus();
      });
      d.append(form);d.showModal();(text.value?url:text).focus();
    });
    open.classList.add('rkv-link');field.after(open);
  }
  // Zapis „nazwa | wartość” w osobnych polach zamiast ręcznego pisania kresek.
  function pairs(field,hints,addLabel){
    field.nextElementSibling?.matches('.rkv-pairs') && field.nextElementSibling.remove();
    field.hidden=true;
    const wrap=el('div','','rkv-pairs');wrap.dataset.columns=hints.length;
    const save=()=>{
      field.value=all('.rkv-pair',wrap).map(row=>all('input,textarea',row).map(i=>i.value.replace(/\|/g,'/').replace(/\s+/g,' ').trim())).filter(cells=>cells.some(Boolean)).map(cells=>cells.join(' | ').replace(/( \| )+$/,'')).join('\n');
      changed(field);
    };
    const add=button(addLabel,()=>{one('input',row([])).focus();});
    function row(cells){
      const box=el('div','','rkv-pair');
      hints.forEach((hint,i)=>{
        const input=el(i===1?'textarea':'input');input.value=cells[i]||'';input.placeholder=hint;input.setAttribute('aria-label',hint.split(',')[0]);
        input.addEventListener('input',event=>{event.stopPropagation();save();});box.append(input);
      });
      box.append(button('Usuń',()=>{box.remove();save();}));
      add.before(box);
      return box;
    }
    wrap.append(add);
    const lines=field.value.split(/\r?\n/).filter(line=>line.trim());
    for(const line of lines){
      const cells=line.split('|').map(cell=>cell.trim());
      if(cells.length>hints.length) cells.splice(hints.length-1,cells.length,cells.slice(hints.length-1).join('/'));
      row(cells);
    }
    if(!lines.length) row([]);
    field.after(wrap);
  }
  function enhance(root){
    all('textarea[data-pairs]',root).forEach(field=>pairs(field,field.dataset.pairs.split('|'),'Dodaj kolejny'));
    all('textarea[data-links]',root).forEach(links);
    if(!mediaAccess) return;
    all('textarea[data-documents]',root).forEach(documents);
    all('input[data-image],select[name="featured_image"],select[name="og_image"],select[name="block_media_url[]"],input[name="featured_image"],input[name="cover_image"],input[name="photo"],input[name="hero_image"],input[name="image_url"],input[name="og_image"]',root).filter(f=>!['file','hidden'].includes(f.type)).forEach(single);
    all('textarea[data-gallery]',root).forEach(gallery);
  }
  enhance(document);
  const blocks=one('.page-blocks');
  if(blocks && one('.page-block-editor',blocks)){
    const specimen=one('.page-block-editor',blocks).cloneNode(true);
    all('.rkv-choice,.rkv-gallery,.rkv-pairs',specimen).forEach(n=>n.remove());
    all('[data-enhanced]',specimen).forEach(n=>{delete n.dataset.enhanced;n.hidden=false;});
    const types={hero:['title','text','media_url','button_label','button_url'],text:['title','text'],image_text:['title','text','media_url','button_label','button_url'],cards:['title','text','items'],faq:['title','items'],gallery:['title','text','gallery'],cta:['title','text','cta_variant','button_label','button_url'],map:['title','text','map_address','map_embed_url'],form:['title','text','form_type','button_label'],html:['html']};
    const arrange=()=>{
      all('.page-block-editor',blocks).forEach((section,i)=>{
        const select=one('[name="block_type[]"]',section);
        one('summary b',section).textContent=one('[name="block_title[]"]',section).value||select.selectedOptions[0].textContent;
        one('summary span',section).textContent=select.value?select.selectedOptions[0].textContent:'Pusta część, nie pokaże się na stronie';
        const schema=one('[name^="block_schema_enabled"]',section);
        if(schema) schema.name='block_schema_enabled['+i+']';
      });
      blocks.dispatchEvent(new Event('sectionschange'));
    };
    function setup(section) {
      const field=key=>one('[name="block_'+key+'[]"]',section);
      const select=field('type'), plain=field('text'), rich=field('rich');
      const actions=el('div','','actions rkv-block-buttons');
      function move(up){
        const sibling=up?section.previousElementSibling:section.nextElementSibling;
        if(!sibling) return;
        if(up) sibling.before(section); else sibling.after(section);
        arrange();changed(select);
      }
      actions.append(button('Przesuń w górę',()=>move(true)),button('Przesuń w dół',()=>move(false)),button('Usuń tę część',()=>{
        if(select.value && !confirm('Usunąć tę część strony?')) return;
        section.remove();arrange();changed(blocks);
      }));
      section.append(actions);
      const {visual,area}=richEditor(plain,rich);
      const update=()=>{
        const keys=types[select.value]||[];
        for(const label of all('label.field',section)) {
          const name=one('[name]',label)?.name||'';
          const key=name.replace('block_','').split('[')[0];
          label.hidden=key==='type' ? document.body.dataset.editorMode==='client' && !!select.value : !keys.includes(key) && !(key==='schema_enabled' && document.body.dataset.editorMode==='agency' && !!select.value);
        }
        const advanced=one('[data-section-advanced]',section);
        if(advanced)advanced.hidden=!select.value;
        plain.hidden=select.value==='text';visual.hidden=!plain.hidden;
        if(!plain.hidden){rich.value='';area.textContent=plain.value;}
        const items=field('items'),caption=items.closest('label').firstChild;
        if(select.value==='faq'){caption.textContent='Pytania i odpowiedzi';pairs(items,['Pytanie','Odpowiedź'],'Dodaj pytanie');}
        if(select.value==='cards'){caption.textContent='Kafelki';pairs(items,['Tytuł','Opis','Adres odnośnika, np. /kontakt'],'Dodaj kafelek');}
        arrange();
      };
      field('title').addEventListener('input',arrange);
      select.addEventListener('change',update);
      plain.addEventListener('input',()=>{if(!plain.hidden) area.textContent=plain.value;});
      update();
    }
    all('.page-block-editor',blocks).forEach(setup);
    const addBlock=type=>{
      const section=specimen.cloneNode(true);
      for(const f of all('input,textarea,select',section)){
        if(f.type==='checkbox') f.checked=false;
        else if(f.tagName==='SELECT') {f.selectedIndex=0;if(f.name==='block_type[]') {all('option[value="html"]',f).forEach(o=>{if(document.body.dataset.editorMode!=='agency') o.remove();}); f.value=type;}}
        else f.value=f.name==='block_original[]'?'-1':'';
      }
      section.open=true;
      blocks.append(section);enhance(section);setup(section);changed(section);
      section.scrollIntoView({block:'center'});
      one('[name="block_title[]"]',section).focus({preventScroll:true});
    };
    const add=button('Dodaj nową część strony',()=>{
      const d=dialog('Co chcesz dodać?'), grid=el('div','','rkv-templates');
      for(const o of all('[name="block_type[]"] option',specimen)){
        if(!o.value || (o.value==='html' && document.body.dataset.editorMode!=='agency')) continue;
        const tile=button(o.textContent,()=>{d.close();addBlock(o.value);});
        tile.dataset.type=o.value;
        grid.append(tile);
      }
      d.append(grid);d.showModal();
    });
    blocks.after(add);
  }
  function richEditor(plain,rich){
      const visual=el('div','','rkv-rich'), tools=el('div','','actions'), area=el('div','','rkv-editable');
      area.contentEditable='true';area.role='textbox';area.setAttribute('aria-multiline','true');area.setAttribute('aria-label',plain.closest('label')?.firstChild?.textContent?.trim()||'Tekst sekcji');
      if(rich===plain && !/<\/?[a-z][^>]*>/i.test(plain.value)) area.textContent=plain.value;
      else if(rich.value) {
        const source=document.createElement('template');source.innerHTML=rich.value;
        for(const node of all('*',source.content)){
          if(!['A','P','DIV','UL','OL','LI','STRONG','B','EM','I','BR','H2','H3','H4','BLOCKQUOTE','IMG'].includes(node.tagName)){
            node.replaceWith(document.createTextNode(node.textContent));continue;
          }
          for(const attribute of Array.from(node.attributes)){
            const ok=(node.tagName==='A' && attribute.name==='href' && /^(https?:\/\/|mailto:|tel:|\/(?!\/)|#)/i.test(attribute.value))
              || (node.tagName==='IMG' && (attribute.name==='alt'||attribute.name==='src'&&/^\/(uploads|assets)\/[a-zA-Z0-9_./-]+$/.test(attribute.value)));
            if(!ok)node.removeAttribute(attribute.name);
          }
        }
        area.append(source.content);
      }
      else area.textContent=plain.value;
      function sync(){rich.value=area.innerHTML;if (plain!==rich) plain.value=area.innerText;changed(plain);}
      area.addEventListener('input',sync);
      area.addEventListener('paste',e=>{e.preventDefault();document.execCommand('insertText',false,e.clipboardData.getData('text/plain'));});
      area.addEventListener('drop',e=>e.preventDefault());
      const cmd=(key,arg)=>{area.focus();document.execCommand(key,false,arg);sync();};
      for(const [label,key,arg] of [['Pogrub','bold'],['Kursywa','italic'],['Nagłówek','formatBlock','h3'],['Akapit','formatBlock','p'],['Lista','insertUnorderedList'],['Numeracja','insertOrderedList'],['Usuń link','unlink']]){
        tools.append(button(label,()=>cmd(key,arg)));
      }
      tools.append(button('Link',()=>{
        const url=prompt('Wpisz adres odnośnika','https://');
        if(url && /^(https?:\/\/|mailto:|tel:|\/(?!\/)|#)/i.test(url)) cmd('createLink',url);
      }));
      if(mediaAccess && plain!==rich) tools.append(button('Zdjęcie',()=>choose((path,alt)=>{
        const img=thumb(path,alt);img.setAttribute('src',path);cmd('insertHTML',img.outerHTML);
      })));
      tools.addEventListener('mousedown',e=>e.preventDefault());
      visual.append(tools,area);
      plain.after(visual);
      return {visual,area};
  }
  for(const field of all('textarea[data-rich-field]')){
    const required=field.required;
    const {area}=richEditor(field,field);
    field.hidden=true;field.required=false;
    if(required){
      area.setAttribute('aria-required','true');
      field.form.addEventListener('submit',e=>{
        if(!area.innerText.trim()){e.preventDefault();area.focus();area.setAttribute('aria-invalid','true');}
      });
    }
  }
  for(const flag of all('[name=page_form_enabled],[name=page_cta_enabled]')){
    const prefix=flag.name.replace(/enabled$/,'');
    const type=prefix==='page_form_'?'form':'cta';
    const hint=el('p',type==='form'?'Formularz jest już w sekcjach. Możesz go tam edytować.':'Zachęta do kontaktu jest już w sekcjach. Możesz ją tam edytować.','rkv-hint field--wide');
    hint.dataset.placed=type;
    const label=flag.closest('label');
    label.before(hint);
    const render=()=>{
      const placed=all('[name="block_type[]"]',flag.form).some(choice=>choice.value===type);
      label.hidden=placed;
      hint.hidden=!placed;
      for(const other of Array.from(flag.form.elements)){
        if(other!==flag && other.name?.startsWith(prefix)){
          const box=other.closest('label');
          if(box)box.hidden=placed||!flag.checked;
        }
      }
    };
    blocks?.addEventListener('sectionschange',render);
    flag.addEventListener('change',render);render();
  }
  const scope=one('[data-scope]'),target=one('[data-targets]');
  if(scope && target){
    const choices=JSON.parse(target.dataset.targets);
    const render=()=>{
      const values=choices[scope.value]||{},selected=target.value;
      target.replaceChildren(new Option('Wybierz…',''));
      for(const [slug,name] of Object.entries(values))target.append(new Option(name,slug,false,slug===selected));
      target.closest('label').hidden=scope.value==='global';target.required=scope.value!=='global';
    };
    scope.addEventListener('change',()=>{target.value='';render();});render();
  }
  const menu=one('[data-site-menu]');
  if(menu){
    const field=one('[name=site_links]',menu),pages=JSON.parse(field.dataset.pages),rows=JSON.parse(field.value),list=one('[data-menu-rows]',menu);
    let dragging=null;
    const save=()=>{field.value=JSON.stringify(rows);changed(field);};
    const move=(row,to)=>{
      if(to<0||to>=rows.length||!rows.includes(row))return;
      rows.splice(rows.indexOf(row),1);rows.splice(to,0,row);save();draw(row);
    };
    function draw(focus){
      list.replaceChildren();
      rows.forEach((row,index)=>{
        const card=el('div','','rkv-menu-item');card.classList.toggle('sub',!!row.parent);
        card.classList.toggle('muted',row.hidden);
        const tools=el('div','','actions');
        const handle=el('span','⠿ '+(index+1),'rkv-drag');handle.draggable=true;handle.title='Przeciągnij pozycję';
        handle.addEventListener('dragstart',e=>{dragging=row;e.dataTransfer.setData('text/plain',row.id);e.dataTransfer.effectAllowed='move';});
        handle.addEventListener('dragend',()=>{dragging=null;});
        card.addEventListener('dragover',e=>{if(dragging){e.preventDefault();card.classList.add('over');}});
        card.addEventListener('dragleave',()=>card.classList.remove('over'));
        card.addEventListener('drop',e=>{e.preventDefault();if(dragging)move(dragging,index);dragging=null;});
        const up=button('↑',()=>move(row,index-1)),down=button('↓',()=>move(row,index+1));
        up.disabled=index===0;down.disabled=index===rows.length-1;
        up.setAttribute('aria-label','Przenieś wyżej');down.setAttribute('aria-label','Przenieś niżej');
        const del=button('Usuń odnośnik',()=>{
          if(!confirm('Usunąć odnośnik z menu? Treść strony pozostanie bez zmian.'))return;
          for(const child of rows)if(child.parent===row.id)child.parent='';
          rows.splice(index,1);save();draw();
        });
        tools.append(handle,up,down,del);card.append(tools);
        const label=(title,control)=>{const box=el('label',title,'field');box.append(control);card.append(box);return box;};
        const name=el('input');name.required=true;name.maxLength=80;name.value=row.name;
        name.addEventListener('input',()=>{row.name=name.value;save();});
        name.addEventListener('change',()=>{for(const o of all('[data-parent] option',list))if(o.value===row.id)o.textContent=row.name;});
        label('Nazwa',name);
        const link=el('select');link.append(new Option('Adres zewnętrzny','ext'));
        for(const [url,text] of Object.entries(pages))link.append(new Option(text+' · '+url,url));
        if(row.url.startsWith('/') && !pages[row.url])link.append(new Option('Nieopublikowana strona · '+row.url,row.url));
        link.value=row.url.startsWith('/')?row.url:'ext';label('Dokąd prowadzi',link);
        const external=el('input');external.type='url';external.placeholder='https://';external.value=link.value==='ext'?row.url:'';
        const extBox=label('Adres zewnętrzny',external);extBox.hidden=link.value!=='ext';external.required=!extBox.hidden;
        external.addEventListener('input',()=>{row.url=external.value;save();});
        link.addEventListener('change',()=>{
          extBox.hidden=link.value!=='ext';external.required=!extBox.hidden;
          row.url=extBox.hidden?link.value:external.value;
          if(!row.name||row.name==='Nowa pozycja')name.value=row.name=pages[row.url]||'';
          save();
        });
        const parent=el('select');parent.dataset.parent='';parent.append(new Option('Poziom główny',''));
        for(const opt of rows)if(opt.id!==row.id&&!opt.parent&&!opt.button)parent.append(new Option(opt.name,opt.id));
        parent.value=row.parent;parent.disabled=!!row.button||rows.some(item=>item.parent===row.id);
        parent.addEventListener('change',()=>{row.parent=parent.value;save();draw(row);});
        label('Pozycja nadrzędna',parent);
        const flags=el('div','','actions');card.append(flags);
        for(const [key,text] of [['hidden','Ukryj'],['footer','Pokaż w stopce'],['button','Wyróżnij przycisk']]){
          const input=el('input');input.type='checkbox';input.checked=!!row[key];
          input.disabled=key==='button' && (!!row.parent||rows.some(item=>item.parent===row.id));
          const box=el('label',text,'field field--switch');box.prepend(input);flags.append(box);
          input.addEventListener('change',()=>{
            if(key==='button' && input.checked) for(const item of rows)item.button=false;
            row[key]=input.checked;save();draw(row);
          });
        }
        list.append(card);if(row===focus)name.focus({preventScroll:true});
      });
    }
    one('[data-menu-add]',menu).addEventListener('click',()=>{
      const row={id:'link'+crypto.randomUUID(),name:'Nowa pozycja',url:'/',parent:'',button:false,hidden:false,footer:false};
      rows.push(row);save();draw(row);list.lastElementChild.scrollIntoView({block:'center'});
    });
    draw();
  }
  // Wynik wyszukiwania z ekranu Start otwiera od razu właściwe pole.
  const wanted=(new URLSearchParams(location.search).get('find')||'').replace(/\s+/g,' ').trim().toLowerCase();
  if(wanted){
    const flat=text=>text.replace(/\s+/g,' ').toLowerCase();
    const field=all('.content form :is(input:not([type=hidden]),textarea,.rkv-editable)').find(f=>f.name!=='block_rich[]' && flat(f.isContentEditable?f.innerText||f.textContent:f.value||'').includes(wanted));
    if(field){
      for(let box=field.closest('details');box;box=box.parentElement.closest('details')) box.open=true;
      const box=field.closest('label')||field.parentElement;
      const visible=field.hidden?all('.rkv-editable,.rkv-pairs input,.rkv-pairs textarea',box).find(f=>flat(f.value??f.innerText).includes(wanted))||one('button',box)||field:field;
      visible.scrollIntoView({block:'center'});visible.focus({preventScroll:true});
    }
  }
  const dirty=new Set();
  for(const form of all('form[data-content-form],form.page-editor,form.lead-status-form,form[data-details],form.rkv-form')){
    const name=one('[name="title"],[name="name"]',form), slug=one('[name="slug"]',form), summary=one('[name="excerpt"],[name="summary"]',form);
    function suggest(source,destination,format) {
      if(!source || !destination || destination.value || one('input[name="id"]',form) || new URLSearchParams(location.search).has('id')) return;
      let manual=false;
      destination.addEventListener('input',()=>{manual=true;});
      source.addEventListener('input',()=>{if(!manual) destination.value=format(source.value);});
    }
    suggest(name,slug,s=>s.toLowerCase().replace(/ł/g,'l').normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'').slice(0,150));
    suggest(name,one('[name="meta_title"]',form),s=>s.slice(0,190));
    suggest(summary,one('[name="meta_description"]',form),s=>s.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').slice(0,160));
    form.addEventListener('input',()=>dirty.add(form));
    form.addEventListener('change',()=>dirty.add(form));
    form.addEventListener('submit',e=>{if(e.submitter?.value!=='preview' && !e.defaultPrevented) dirty.delete(form);});
  }
  window.addEventListener('beforeunload',event=>{
    if(dirty.size){event.preventDefault();event.returnValue='';}
  });
  for(const table of all('table.rkv-stack')){
    const captions=all('thead th',table).map(th=>th.textContent.trim());
    for(const row of all('tbody tr',table)){
      if(row.cells.length===captions.length){
        Array.from(row.cells).forEach((td,i)=>{if(!td.querySelector('img') && !td.querySelector('.actions'))td.dataset.caption=captions[i];});
      }
    }
  }
  const filter=one('[data-filter-table]');
  if(filter) filter.addEventListener('input',()=>{
    for(const row of all('table.page-table tbody tr')) row.hidden=!row.textContent.toLocaleLowerCase('pl').includes(filter.value.trim().toLocaleLowerCase('pl'));
  });
  function guide(){
    const d=dialog('Jak poprawić coś na stronie');
    for(const [path,heading,tip] of [['/admin','Tekst, który widzisz na stronie','Skopiuj kilka słów, wklej je w wyszukiwarkę na ekranie Start i kliknij wynik.'],[document.body.dataset.editorIndex||'','Dowolna strona witryny','Mapa pokazuje wszystkie adresy i prowadzi do właściwego formularza.'],['/admin/pages','Podstrona, np. „Kontakt”','Kliknij ją na liście. Potem kliknij część strony, którą chcesz zmienić, i zapisz.'],['/admin/catalog/products','Produkt','Znajdź go po nazwie, kliknij i popraw opis lub zdjęcia.'],['/admin/media','Zdjęcia','Przeciągnij pliki na ekran biblioteki. Potem wybierzesz je przy edycji strony.'],['/admin/leads','Wiadomości od klientów','Otwórz listę, oddzwoń lub odpisz, a potem zmień status.']]){
      if(!path||!all('nav a').some(link=>link.getAttribute('href')===path)) continue;
      const link=el('a',heading); link.href=path;
      d.append(link,el('p',tip));
    }
    d.append(el('p','Możesz też otworzyć swoją stronę i kliknąć „Edytuj tę stronę” w lewym dolnym rogu. Poprzednią wersję podstrony przywrócisz na dole jej formularza.'));
    d.showModal();
  }
  one('[data-guide]')?.addEventListener('click',guide);
  try{
    if(/^\/admin\/?$/.test(location.pathname) && !localStorage.getItem('rkv-guide-090') && one('.quick-panel')){
      const hint=el('section','','panel rkv-onboarding');
      hint.append(el('b','Pierwszy raz w panelu?'), button('Zobacz, jak to działa',guide),button('Pomiń',()=>hint.remove()));
      one('.quick-panel').after(hint);localStorage.setItem('rkv-guide-090','1');
    }
  } catch {}
  if(document.body.dataset.editorMode==='client'){
    const tips={
      slug:'To część adresu strony. Po publikacji zmiana może unieważnić stare linki.',
      meta_title:'Proponowany tytuł w wynikach wyszukiwania. Najważniejsze słowa umieść na początku.',
      meta_description:'Napisz jedno lub dwa zdania o tym, co czytelnik znajdzie na stronie.',
      alt:'Opisz krótko to, co widać na zdjęciu. To pomaga osobom używającym czytników ekranu.',
      gallery:'Ustaw kolejność przez przeciąganie zdjęć lub użyj strzałek. Usunięcie z galerii zachowa zdjęcie w bibliotece.',
      show_in_menu:'W menu pojawią się tylko opublikowane strony.'
    };
    for(const [name,copy] of Object.entries(tips)){
      const control=one('[name="'+name+'"]');
      const field=control?.closest('label');
      if(!field) continue;
      const hint=el('small',copy,'rkv-hint');hint.id='rkv-hint-'+name;
      field.append(hint);control.setAttribute('aria-describedby',hint.id);
    }
  }
})();
