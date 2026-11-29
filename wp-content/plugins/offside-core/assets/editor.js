(function (wp) {
    'use strict';
    const el = wp.element.createElement;
    const {useState, useEffect, useRef, createPortal} = wp.element;
    const {TextControl, TextareaControl, ComboboxControl, Button, Notice, ToggleControl} = wp.components;
    function InvestigationPanel() {
        const data = wp.data.useSelect((select) => ({
            meta: select('core/editor').getEditedPostAttribute('meta') || {},
            id: select('core/editor').getCurrentPostId(),
            type: select('core/editor').getCurrentPostType(),
            author: select('core/editor').getEditedPostAttribute('author')
        }), []);
        const {editPost} = wp.data.useDispatch('core/editor');
        const [search, setSearch] = useState('');
        const [options, setOptions] = useState([]);
        const [error, setError] = useState(false);
        const [authors, setAuthors] = useState([]);
        useEffect(() => { if (window.offsideEditor.workflow) { wp.apiFetch({path:'/offside/v1/authors'}).then(setAuthors).catch(()=>{}); } }, []);
        const ids = data.meta._offside_related_ids || [];
        function setMeta(key, value) { editPost({meta: {[key]: value}}); }
        useEffect(() => {
            let active = true;
            const timer = setTimeout(() => {
                wp.apiFetch({path: '/offside/v1/related?post_id=' + data.id + '&search=' + encodeURIComponent(search)})
                    .then((posts) => { if (active) { setOptions(posts); setError(false); } })
                    .catch(() => { if (active) { setError(true); } });
            }, 250);
            return () => { active = false; clearTimeout(timer); };
        }, [search, data.id]);
        return el(wp.editor.PluginDocumentSettingPanel, {name: 'offside-details', title: 'Offside — деталі / details', initialOpen: true},
            el('p', {}, 'Lead: Excerpt / Уривок. Author, date and featured image: standard post settings. Мова й переклади: Languages.'),
            el(TextareaControl, {label: 'Ключові висновки / Key findings', help: 'Один висновок на рядок. Необов’язково.', value: data.meta._offside_key_findings || '', onChange: (v) => setMeta('_offside_key_findings', v)}),
            el(TextareaControl, {label: 'Виправлення / Corrections', help: 'Зазначте дату та зміст виправлення. Тільки публічні примітки.', value: data.meta._offside_corrections || '', onChange: (v) => setMeta('_offside_corrections', v)}),
            el(TextControl, {label: 'Дата оновлення / Updated date', type: 'date', help: 'Необов’язкова редакційна дата. Без неї показується дата останнього збереження WordPress.', value: data.meta._offside_updated_date || '', onChange: (v) => setMeta('_offside_updated_date', v)}),
            window.offsideEditor.workflow && el(ToggleControl, {label:'Власний підпис зображення для цієї версії',checked:!!data.meta._offside_caption_override,onChange:(v)=>setMeta('_offside_caption_override',v)}),
            data.meta._offside_caption_override && el(TextareaControl,{label:'Підпис головного зображення',help:'Не змінює спільні медіадані. Порожнє поле прибирає підпис.',value:data.meta._offside_image_caption || '',onChange:(v)=>setMeta('_offside_image_caption',v)}),
            data.type === 'offside_change' && el(TextControl,{label:'Публічний slug після застосування',value:data.meta._offside_target_slug || '',onChange:(v)=>setMeta('_offside_target_slug',v)}),
            authors.length > 0 && el(ComboboxControl,{label:'Автор матеріалу',value:String(data.author),options:authors.map((a)=>({value:String(a.id),label:a.name})),onChange:(v)=>v&&editPost({author:Number(v)})}),
            el(ComboboxControl, {label: 'Додати пов’язане / Add related', value: null, options: options.filter((p) => !ids.includes(p.id)).map((p) => ({value: String(p.id), label: p.title})), onFilterValueChange: setSearch,
                onChange: (v) => { if (v && !ids.includes(Number(v))) { setMeta('_offside_related_ids', ids.concat(Number(v))); } }}),
            error && el(Notice, {status: 'error', isDismissible: false}, 'Не вдалося завантажити пов’язані матеріали. Перевірте з’єднання.'),
            el('p', {}, 'Пошук: до 20 опублікованих матеріалів тієї самої мови. Для іншої мови спочатку збережіть Languages і перезавантажте редактор.'),
            ids.map((id) => el('div', {key: id, style: {marginBottom: '8px'}},
                el('span', {}, (options.find((p) => p.id === id) || {}).title || ('Матеріал / Item #' + id)),
                el(Button, {variant: 'link', isDestructive: true, style: {marginLeft: '8px'}, onClick: () => setMeta('_offside_related_ids', ids.filter((n) => n !== id))}, 'Прибрати / Remove')))
        );
    }
    wp.plugins.registerPlugin('offside-investigation-details', {render: InvestigationPanel});
    function WorkflowPanel() {
        const {id,dirty,saving,saveable,saveLocked} = wp.data.useSelect((s)=>({id:s('core/editor').getCurrentPostId(),dirty:s('core/editor').isEditedPostDirty(),saving:s('core/editor').isSavingPost(),saveable:s('core/editor').isEditedPostSaveable(),saveLocked:s('core/editor').isPostSavingLocked()||s('core/editor').isPostLocked()}),[]);
        const [state,setState] = useState(null); const [busy,setBusy]=useState(false); const [message,setMessage]=useState('');
        const [toolbar,setToolbar]=useState(null); const requestSequence=useRef(0); const operationBusy=useRef(false); const saveRef=useRef(null);
        function refresh(){const request=++requestSequence.current; return wp.apiFetch({path:'/offside/v1/workflow/'+id}).then((next)=>{if(request===requestSequence.current){setState(next);} return next;}).catch((e)=>setMessage(e.message));}
        useEffect(()=>{if(!saving){refresh();}},[id,saving,dirty]);
        async function save(){
            if(operationBusy.current||saving||busy||saveLocked||!state||!state.can_edit){return;}
            if(!dirty||!saveable){setMessage('Немає незбережених змін / No unsaved changes.');return;}
            operationBusy.current=true;setBusy(true);setMessage('');
            try{await wp.data.dispatch('core/editor').savePost();if(wp.data.select('core/editor').didPostSaveRequestSucceed()){setMessage('Збережено. Передача, затвердження та застосування виконуються окремо.');await refresh();}}
            catch(error){setMessage(error.message);}finally{operationBusy.current=false;setBusy(false);}
        }
        saveRef.current=save;
        useEffect(()=>{
            let host;const install=()=>{const header=document.querySelector('.editor-header__settings');if(header&&!host){host=document.createElement('div');host.className='offside-editor-toolbar';header.prepend(host);setToolbar(host);return true;}return false;};
            const observer=new MutationObserver(()=>{if(install()){observer.disconnect();}});if(!install()){observer.observe(document.body,{childList:true,subtree:true});}
            return()=>{observer.disconnect();if(host){host.remove();}};
        },[id]);
        useEffect(()=>{
            return window.offsideBindSaveShortcut(document,()=>{if(saveRef.current){saveRef.current();}});
        },[id]);
        const labels={submit:'Передати на перевірку',ready:'Перевірено — передати Publisher',return:'Повернути на доопрацювання',approve:'Явно затвердити — Approved',publish:'Опублікувати / застосувати Approved',start_change:'Підготувати окрему редакцію',create_translation:'Додати чернетку перекладу'};
        function operation(name){
            if(operationBusy.current||dirty||saving||saveLocked){return;}
            operationBusy.current=true;
            setBusy(true);setMessage('');
            wp.apiFetch({path:'/offside/v1/workflow/'+id,method:'POST',data:{operation:name}}).then((r)=>{
                if(r.edit_url){window.location.assign(r.edit_url);return;}
                if(r.public_url){window.location.assign(r.public_url);return;}
                if(r.media_id){wp.data.dispatch('core/editor').editPost({featured_media:r.media_id});setMessage('Незалежну копію створено. Відредагуйте її у Media Library, потім збережіть редакцію.');refresh();return;}
                if((r.can_edit===false||r.handoff)&&r.list_url){window.location.assign(r.list_url);return;}
                window.location.reload();
            }).catch((e)=>{setMessage(e.message);refresh();}).finally(()=>{operationBusy.current=false;setBusy(false);});
        }
        const stage=state&&(state.stage?state.stage.label:({draft:'Draft',pending:'Review',offside_approved:'Approved',publish:'Published'}[state.status]||state.status));
        const saveButton=()=>el(Button,{variant:'primary',disabled:busy||saving||saveLocked||!saveable||!dirty||!state||!state.can_edit,onClick:save},saving?'Збереження…':dirty?'Зберегти / Save':'Збережено / Saved');
        return el(wp.element.Fragment,null,
          toolbar&&createPortal(el(wp.element.Fragment,null,el('span',{className:'offside-stage','aria-live':'polite'},stage),saveButton()),toolbar),
          el(wp.editor.PluginDocumentSettingPanel,{name:'offside-workflow',title:'Offside — погодження',initialOpen:true},
            el('p',{},'Draft → Review → Approved → Published. Збережіть зміни перед наступною дією.'),
            state&&el('p',{},'Стан: '+stage),
            saveButton(),
            el('p',{},'Ctrl+S / ⌘S зберігає тут і в полотні блоків. Збереження не передає та не публікує матеріал.'),
            state&&state.origin>0&&el('p',{},'Непублічна редакція матеріалу #'+state.origin+'. Чинна публікація не змінюється до явного застосування.'),
            state&&state.applied&&el(Notice,{status:'info',isDismissible:false},'Застосовано. Ця редакція доступна лише для читання.'),
            (dirty||saving)&&el('p',{},'Спочатку збережіть матеріал. Дії погодження тимчасово заблоковані.'),
            message&&el(Notice,{status:'info',isDismissible:false},message),
            state&&state.actions.filter((a)=>a!=='ready'||!state.reviewed).map((a)=>el(Button,{key:a,variant:'secondary',disabled:busy||dirty||saving||saveLocked,onClick:()=>operation(a),style:{display:'block',marginBottom:'10px'}},labels[a])),
            state&&!state.applied&&state.status!=='publish'&&el(Button,{variant:'secondary',disabled:busy||dirty||saving||saveLocked,onClick:()=>operation('clone_media')},'Незалежна копія головного медіа'),
            state&&el('p',{},el('a',{href:state.preview,target:'_blank',rel:'noreferrer'},'Захищений перегляд збереженої редакції'))
          )
        );
    }
    if(window.offsideEditor.workflow){wp.plugins.registerPlugin('offside-editorial-workflow',{render:WorkflowPanel});}
})(window.wp);
