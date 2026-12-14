(function(wp,c){
'use strict';
const {createElement:h,createPortal,useState:use,useEffect:effect,Fragment:F}=wp.element;
const {Button,Notice,SelectControl,TextControl,TextareaControl,CheckboxControl,Spinner,Modal}=wp.components;
const {MediaUpload,MediaUploadCheck}=wp.blockEditor;
const Menu=wp.editor.PluginMoreMenuItem||wp.editPost?.PluginMoreMenuItem;
const req=(path,method='GET',data)=>wp.apiFetch({path:'/cgm-sp/v1/posts/'+path,method,data});
const when=t=>t&&t!=='0000-00-00 00:00:00'?wp.date.date('M j, Y · g:i a',t.includes('T')?t:t.replace(' ','T')+'Z',c.timezone):'On publication';
const options=obj=>Object.entries(obj).map(([value,label])=>({value,label}));
const section=(title,...body)=>h('details',{className:'cgms-details'},h('summary',{},title),...body);
const row=(...children)=>h('div',{className:'cgms-row'},...children);
const sub=text=>h('div',{className:'cgms-sub'},text);
const warn=text=>text&&h('div',{className:'cgms-warning',role:'status'},text);
const net={facebook:['Facebook','f','#1768cd'],twitter:['X','X','#17191c'],x:['X','X','#17191c'],linkedin:['LinkedIn','in','#0967ab'],instagram:['Instagram','◎','#bc2974'],threads:['Threads','@','#18191b'],bluesky:['Bluesky','B','#1875eb'],pinterest:['Pinterest','P','#bd122c'],youtube:['YouTube','▶','#b91923'],tiktok:['TikTok','♪','#222']};
const name=k=>net[k]?.[0]||k;
const icon=k=>h('span',{className:'cgms-icon','aria-hidden':true,style:{'--network':net[k]?.[2]||'#475781'}},net[k]?.[1]||k?.slice(0,1).toUpperCase());
function RecallControls({id, onUpdate}) {
    const {createElement:e,useState:state,useEffect:effect,Fragment:Group}=wp.element;
    const [data,set]=state(null),[busy,wait]=state(false),[error,fail]=state('');
    const path='/cgm-sp/v1/posts/'+id;
    const initial=()=>wp.apiFetch({path});
    effect(()=>{
        let live=true,timer;
        async function poll(){
            try {
                const next=await initial();
                if(!live)return;
                set(next);
                if(['queued','running','retry'].includes(next.recall?.state)) timer=setTimeout(poll,4000);
            }catch(err){if(live)fail(err.message);}
        }
        poll();
        return ()=>{live=false;clearTimeout(timer);};
    },[id,busy]);
    if(!data)return error?e('p',{role:'alert'},error):null;
    const info=data.recall;
    if(!info||!data.permissions.recall)return null;
    async function run(action,question){
        if(!window.confirm(question))return;
        wait(true);fail('');
        try {
            const updated=await wp.apiFetch({path:path+'/actions',method:'POST',data:{action,confirm:true,revision:Number(data.state?.revision||0)}});
            set(updated);
            if(onUpdate)onUpdate(updated);
        }catch(err){fail(err.message);}
        finally{wait(false);}
    }
    const button=(label,action,question)=>e(wp.components.Button,{disabled:busy,isDestructive:action==='recall',variant:'secondary',onClick:()=>run(action,question)},label);
    if(!info.can_recall&&info.state==='none')return null;
    return e('section',{style:{padding:'12px',border:'1px solid #b85454',borderRadius:'8px',marginBlock:'12px'}},
        e('strong',{},'Emergency social recall'),
        e('p',{'aria-live':'polite'},({
            none:'Applies to social posts managed by this plugin.',
            queued:'Queued. Social distribution is frozen.',
            running:'Verifying each network. Distribution is frozen.',
            retry:'Waiting for another check. Verify urgent posts directly.',
            confirm:'Review the published posts below. Distribution is frozen.',
            manual:'Immediate manual cleanup required. Check each network.',
            complete:'Recall processing finished. Check each result, including skipped posts.',
            replacement:'Replacement drafts require explicit approval.',
            dismissed:'Recall declined. Existing posts may still be live.'
        })[info.state]),
        info.state!=='none'&&e('ul',{},...info.rows.map((r,i)=>e('li',{key:i},r.platform+' · '+r.account_id+' · '+r.state+' · '+r.message))),
        error&&e('p',{role:'alert'},error),
        e('div',{style:{display:'flex',flexWrap:'wrap',gap:8}},
            info.can_recall&&button('Recall social posts','recall','Remove ALL managed posts for this article, including older occurrences outside the automatic window? This cannot be undone. Pending schedules will also be cancelled.'),
            info.state==='confirm'&&button('Keep live posts','dismiss_recall','Leave published social posts online?'),
            info.state==='manual'&&button('Confirm manual cleanup','resolve_recall','Have you verified every affected account and manually removed all outstanding posts and schedules? This records your confirmation.'),
            info.can_prepare&&data.permissions.schedule&&button('Prepare replacement','prepare_replacement','Prepare a new distribution for editorial approval?'),
            info.state==='replacement'&&!Number(data.state.approved)&&data.permissions.approve&&button('Approve replacement','approve','Approve this saved version for publication when verified?')));
}

function Launcher(){
 const [open,toggle]=use(false),[host,target]=use(null);
 const id=wp.data.useSelect(s=>s('core/editor').getCurrentPostId(),[]);
 effect(()=>{
   // The native More menu remains available when a custom editor replaces the toolbar.
   let slot=document.createElement('div');slot.className='cgms-slot';
   const mount=()=>{const bar=document.querySelector('.editor-header__settings,.edit-post-header__settings');
     if(bar&&slot.parentNode!==bar){bar.prepend(slot);target(slot);}};
   mount();const observer=new MutationObserver(()=>{if(!slot.isConnected)mount();});
   observer.observe(document.body,{childList:true,subtree:true});
   return()=>{observer.disconnect();slot.remove();};
 },[]);
 const launch=()=>toggle(true);
 return h(F,{},host&&createPortal(h(Button,{className:'cgms-launch',icon:'share',label:'Social publishing',showTooltip:true,'aria-haspopup':'dialog',onClick:launch},'Social'),host),
 Menu&&h(Menu,{icon:'share',onClick:launch},'Social publishing'),
 open&&h(Quick,{key:id,id,close:()=>toggle(false)}));
}
function Quick({id,close}){
 const {saving,unsaved}=wp.data.useSelect(s=>{const e=s('core/editor');return {saving:e.isSavingPost(),unsaved:e.isEditedPostDirty()};},[]);
 const [base,version]=use(0),[d,set]=use(null),[v,update]=use({}),[busy,wait]=use(false),[msg,notice]=use(null),[dirty,mark]=use(false),[sel,select]=use(''),[ai,suggest]=use(null),[job,track]=use(null);
 const [specific,scope]=use(false),[picture,pick]=use(null),[checking,verify]=use(false),[failed,failure]=use(false);
 const error=e=>notice(['error',e.message||'Unable to load publishing information.']);
 const apply=res=>{version(Number(res.state?.revision||0));set(res);update({...res.state?.overrides});mark(false);failure(false);pick(null);};
 effect(()=>{if(!id||saving||dirty)return;let live=true;req(id).then(r=>{if(live)apply(r);}).catch(e=>{if(live)error(e);});return()=>{live=false;};},[id,saving,dirty]);
 effect(()=>{if(!dirty||!id)return;let live=true;verify(true);
   const timer=setTimeout(()=>req(id+'/preview','POST',{overrides:v}).then(r=>{if(live){set(r);failure(false);}}).catch(e=>{if(live){failure(true);error(e);}}).finally(()=>{if(live)verify(false);}),260);
   return()=>{live=false;clearTimeout(timer);};},[id,v,dirty]);
 effect(()=>{if(!job)return;let live=true,tries=0;const poll=async()=>{try{
 const r=await req(id+'/ai?job='+encodeURIComponent(job.job));if(!live)return;
 if(r.state==='ready'){suggest({...job,text:r.text});track(null);}
 else if(r.state==='failed'||++tries>45){track(null);error({message:r.message||'Suggestion timed out. Your original is unchanged.'});}
 }catch(e){track(null);error(e);}};const timer=setInterval(poll,4000);return()=>{live=false;clearInterval(timer);};},[job,id]);
 const note=msg&&h(Notice,{status:msg[0],onRemove:()=>notice(null)},msg[1]);
 const dismiss=()=>{if(!busy&&(!dirty||window.confirm('Discard your unsaved social changes?')))close();};
 const modal=(...children)=>h(Modal,{className:'cgms-modal',title:'Social publishing',onRequestClose:dismiss,shouldCloseOnClickOutside:!dirty&&!busy,shouldCloseOnEsc:!busy},...children);
 if(!d)return modal(note||(!id?h('p',{},'Save this article as a draft first.'):h(Spinner)));
 const items=d.plan.items||[], modes={verified:'Verified publication',direct:'Direct scheduling',delayed:'Delayed scheduling',manual:'Manual approval'};
 const route=c.routes.find(r=>r.enabled&&r.brand_id===d.plan.route?.brand_id&&r.domains.includes(d.plan.route.domain))||c.routes.find(r=>r.enabled&&r.brand_id===d.plan.route?.brand_id&&r.domains.includes('*'));
 const brand=c.accounts.find(b=>b.id===route?.brand_id);
 const accounts=(route?.accounts||[]).filter(a=>brand?.channels.some(b=>b.id===a.id));
 const accountName=a=>brand?.channels.find(b=>b.id===a?.id)?.name||brand?.name||'';
 const chosen=(v.account_ids??items.map(i=>i.account_id)).filter(x=>accounts.some(a=>a.id===x));
 const active=accounts.filter(a=>chosen.includes(a.id));
 const account=active.find(a=>a.id===sel)||active[0],key=account?.platform;
 const p=v.platforms?.[key]||{},item=items.find(i=>i.account_id===account?.id);
 const enabled=v.enabled??!Number(d.state?.cancelled||0);
 const change=x=>{verify(true);mark(true);notice(null);update(old=>({...old,...x}));};
 const patch=x=>change({platforms:{...v.platforms,[key]:{...p,...x}}});
 const affect=x=>specific?patch(x):change(x);
 const can=d.permissions.schedule,edit=d.permissions.edit,mode=v.mode||item?.mode||c.mode;
 const btn=(label,fn,disabled=false,variant='secondary')=>h(Button,{onClick:fn,variant,disabled:busy||disabled},label);
 const save=async()=>{wait(true);try{
    await req(id,'PUT',{overrides:v,revision:base});
    wp.data.dispatch('core/notices').createSuccessNotice('Social settings saved.',{type:'snackbar'});close();
 }catch(e){error(e);}finally{wait(false);}};
 const text=specific?p.text:v.text;
 const custom=!!(p.text||p.template_id), customImage=!!p.media_id;
 const current= specific?p.media_id:v.media_id;
 const sharedPreview=items.find(i=>!v.platforms?.[i.platform]?.text&&!v.platforms?.[i.platform]?.template_id);
 const inherited=(specific?item:sharedPreview)?.text||''; const hint='Use automatic captions';
 const immediate=(p.text||(!p.template_id&&v.text))?.trim?.();
 const previewText=immediate&&item?.url&&checking?(immediate.includes(item.url)?immediate:immediate+'\n\n'+item.url):item?.text||'';
 const src=(picture?.id&&picture.id===(p.media_id||v.media_id)?picture.url:'')||item?.preview_media_url||item?.media_url;
 const focus=id=>{select(id);suggest(null);};
 const toggleAccount=a=>{
   const remove=chosen.includes(a.id);
   if(!remove)focus(a.id);
   change({account_ids:remove?chosen.filter(x=>x!==a.id):[...chosen,a.id]});
 };
 const act=async action=>{
 if(['cancel','redistribute','approve'].includes(action)&&!window.confirm({cancel:'Cancel all pending social distribution for this article?',redistribute:'Start a new distribution? Previously published accounts may receive another post.',approve:'Approve this saved version for social distribution?'}[action]))return;
 wait(true);try{await req(id+'/actions','POST',{action,revision:base});apply(await req(id));notice(['success','Request queued. Refresh to check progress.']);}catch(e){error(e);}finally{wait(false);}
 };
 const ask=async task=>{wait(true);try{const r=await req(id+'/ai','POST',{platform:key,text:previewText,task});track({job:r.job,key,original:previewText});suggest(null);}catch(e){error(e);}finally{wait(false);}};
 const stamp=(label,k)=>h(TextControl,{label:label+' ('+c.timezone+')',type:'datetime-local',disabled:!can,value:v[k]?wp.date.date('Y-m-d\\TH:i',v[k],c.timezone):'',onChange:value=>{
 if(!value)return change({[k]:undefined});
 try{const date=wp.date.getDate(value);if(wp.date.date('Y-m-d\\TH:i',date,c.timezone)!==value)throw Error('Check the local time and daylight saving transition.');change({[k]:date.toISOString()});}catch(e){error(e);}
 }});
 const caption=previewText||inherited||hint;
 const advanced=section('Advanced options',
 h(TextControl,{type:'number',label:'Custom base delay in minutes',min:0,value:v.delay??'',disabled:!can,onChange:n=>change({delay:n===''?undefined:Number(n)})}),
 stamp('Earliest release','schedule_gmt'),stamp('Embargo until','embargo_gmt'),
 key&&h(TextControl,{type:'number',min:0,label:name(key)+' extra delay in minutes',value:p.delay??'',disabled:!can,onChange:n=>patch({delay:n===''?undefined:Number(n)})}),
 key&&c.templates?.length>0&&h(SelectControl,{label:name(key)+' template',value:p.template_id||'',disabled:!edit,options:[{value:'',label:'Follow rules'},...c.templates.map(t=>({value:t.id,label:t.name}))],onChange:template_id=>{if(!p.text||window.confirm('Replace the custom caption for this network?'))patch({template_id:template_id||undefined,text:undefined});}}),
 c.ai&&edit&&key&&section('AI suggestions for '+name(key),sub('Only this caption is sent. Review facts, scores and links before accepting.'),
 row(...Object.entries({refine:'Refine',shorten:'Shorten',alternatives:'Alternative',tone:'Tone',hashtags:'Hashtags'}).map(([task,label])=>h('span',{key:task},btn(label,()=>ask(task),!!job||!previewText||checking)))),
 job&&h(Spinner),ai?.key===key&&h('div',{},h('b',{},'Original'),h('p',{},ai.original),h('b',{},'Suggestion'),h('p',{},ai.text),btn('Use for '+name(key),()=>{patch({text:ai.text});scope(true);suggest(null);},ai.original!==previewText),btn('Discard',()=>suggest(null)))),
 section('Delivery status and actions',
 ...d.deliveries.map(i=>h('p',{key:i.account_id},h('b',{},name(i.platform),' · ',i.state),h('br'),'Updated ',when(i.updated_at),i.remote_gmt&&h('span',{},h('br'),'Remote · ',when(i.remote_gmt)),i.error&&h('span',{},i.error))),
 row(btn('Refresh',()=>req(id).then(apply).catch(error),dirty),
 ...Object.entries({sync:'Sync now',retry:'Retry',approve:'Approve',cancel:'Cancel pending',redistribute:'Redistribute'}).filter(([a])=>a==='approve'?d.permissions.approve:a==='cancel'?d.permissions.cancel:can&&(a!=='redistribute'||d.post.status==='publish')).map(([a,label])=>h('span',{key:a},btn(label,()=>act(a),dirty||saving))))));
 const issue=d.plan.error||items.find(i=>i.validation)?.validation||d.deliveries.find(i=>i.error)?.error;
 const quickDelays={'':'Follow rules',0:'At publication',1:'+1 min',5:'+5 min',10:'+10 min',15:'+15 min',30:'+30 min',60:'+1 hour'};
 if(v.delay!=null&&!quickDelays[v.delay])quickDelays[v.delay]='+'+v.delay+' min';
 const image=src&&h('img',{className:'cgms-photo',src,alt:'Selected social image',referrerPolicy:'no-referrer'});
 const shared=items.find(i=>!v.platforms?.[i.platform]?.media_id);
 const thumb=specific?src:(v.media_id&&picture?.id===v.media_id?picture.url:shared?.preview_media_url);
 const networkStyle=key==='instagram';
 return modal(note,h(RecallControls,{id,onUpdate:r=>{if(!dirty)apply(r);else notice(['warning','Recall state changed. Reopen the article before saving overrides.']);}}),h('div',{className:'cgms-layout'},
  h('div',{className:'cgms-fields'},
  h('div',{className:'cgms-label'},h(CheckboxControl,{label:'Share this article',checked:enabled,disabled:!can,onChange:enabled=>change({enabled,...(!enabled?{}:v.account_ids?.length===0?{account_ids:undefined}:{})})}),sub(brand?.name||'No brand')),
  d.subjects?.tags?.length>0&&h('div',{className:'cgms-subjects'},h('strong',{},'Subjects from CGM Nexus'),
  h('div',{className:'cgms-chips'},...d.subjects.tags.map(s=>h('span',{key:s.id||s.name,className:'cgms-subject',title:(s.type_label||s.type||'')+(s.origin==='inherited'?' · inherited':'')},s.name)))),
  enabled&&h(F,{},
 h('div',{className:'cgms-group'},
 h('div',{className:'cgms-label'},h('strong',{},'Share to'),btn('Use defaults',()=>change({account_ids:undefined}),!can||v.account_ids==null,'link')),
 h('div',{className:'cgms-chips'},...accounts.map(a=>h('button',{type:'button',key:a.id,className:'cgms-chip',disabled:!can||busy,'aria-pressed':chosen.includes(a.id),title:accountName(a),onClick:()=>toggleAccount(a)},icon(a.platform),name(a.platform),accounts.filter(b=>b.platform===a.platform).length>1?' · '+accountName(a):'',chosen.includes(a.id)?' ✓':''))),
 !accounts.length&&sub('Connect accounts and map this domain in Social Accounts.')),
 key&&h(F,{},
 h('div',{className:'cgms-label'},h('strong',{},specific?name(key)+' only':'Shared caption and image'),btn(specific?'Edit shared version':'Customize '+name(key),()=>scope(!specific),false,'link')),
 h(TextareaControl,{label:'Caption',hideLabelFromVision:true,value:text??inherited,placeholder:hint,rows:4,disabled:!edit,onChange:text=>affect({text})}),
 h('div',{className:'cgms-label'},sub('The article link is included automatically.'),text!=null&&btn('Reset',()=>affect({text:undefined}),!edit,'link')),
 !specific&&(custom||customImage)&&sub(name(key)+' has its own '+(custom&&customImage?'caption and image':custom?'caption':'image')+'. Customize it separately.'),
 h('div',{className:'cgms-image'},
 thumb&&h('img',{src:thumb,alt:'Social thumbnail',referrerPolicy:'no-referrer'}),
 h('div',{},h('strong',{},current?'Custom image':specific?'Inherited image':'Automatic image'),
 row(h(MediaUploadCheck,{},h(MediaUpload,{allowedTypes:['image'],value:current,onSelect:m=>{pick(m);affect({media_id:m.id});},render:({open})=>btn(thumb?'Change image':'Choose image',open,!edit,'link')})),
 current&&btn('Reset',()=>{pick(null);affect({media_id:undefined});},!edit,'link')))),
 h('div',{className:'cgms-inline'},
 h(SelectControl,{label:'Base delay',options:options(quickDelays),disabled:!can,value:String(v.delay??''),onChange:n=>change({delay:n===''?undefined:Number(n)})}),
 h(SelectControl,{label:'Distribution',value:v.mode||'',options:options({'':'Follow rules',...modes}),disabled:!can,onChange:mode=>change({mode:mode||undefined})})),
 ['direct','delayed'].includes(mode)&&warn('Ocoya may publish even if WordPress misses its scheduled time. A delay cannot guarantee an embargo.')),
 advanced)),
 h('aside',{className:'cgms-preview-pane'},
 h('div',{className:'cgms-label'},h('strong',{},'Post preview'),checking?h(Spinner):sub('Illustrative')),
 !enabled?sub('Save to stop pending distribution.'):!account?sub('Select a social account to preview its post.'):
 h(F,{},active.length>1&&h(SelectControl,{label:'Preview account',hideLabelFromVision:true,value:account.id,onChange:focus,options:active.map(a=>({value:a.id,label:name(a.platform)+' · '+accountName(a)}))}),
 item?h(F,{},h('article',{className:'cgms-card '+key},
 h('div',{className:'cgms-profile'},icon(key),h('strong',{},accountName(account))),
 networkStyle&&image,h('div',{className:'cgms-copy'},caption),!networkStyle&&image,
 !networkStyle&&['facebook','linkedin'].includes(key)&&h('div',{className:'cgms-link'},h('small',{},d.plan.route?.domain),h('strong',{},d.post.title))),
 sub(Array.from(previewText).length+' characters · '+name(key)),
 networkStyle&&sub('Instagram caption links may not be clickable.'),
 item.media_deferred&&sub('Image held locally until release.'),
 h('p',{},h('strong',{},modes[item.mode]),h('br'),when(item.release_gmt),' ',c.timezone)):
 sub(checking?'Preparing preview…':'No post planned for this account. Check your rules.')),
 unsaved&&sub('Preview uses the last saved article. Save article edits to refresh it.'),
 warn(issue))),
 h('div',{className:'cgms-footer'},sub(enabled?items.length+' planned · '+(brand?.name||'No brand'):'Distribution off'),
 row(btn('Close',dismiss),btn('Save changes',save,!dirty||!edit||saving||checking||failed||(enabled&&!chosen.length),'primary'))));
}
wp.plugins.registerPlugin('cgm-social-publisher',{render:Launcher});
})(window.wp,window.CGMSP);
