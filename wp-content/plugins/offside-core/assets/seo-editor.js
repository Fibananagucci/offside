(function(wp){
    'use strict'; const el=wp.element.createElement;
    function Panel(){
        const p=wp.data.useSelect(s=>{const e=s('core/editor');return {type:e.getCurrentPostType(),status:e.getEditedPostAttribute('status'),meta:e.getEditedPostAttribute('meta')||{}};},[]);
        if(!['page','investigation','offside_change'].includes(p.type)){return null;}
        const locked=p.type==='investigation'&&p.status==='publish';
        const change=(key,value)=>wp.data.dispatch('core/editor').editPost({meta:Object.assign({},p.meta,{[key]:value})});
        return el(wp.editor.PluginDocumentSettingPanel,{name:'offside-seo',title:'Offside — SEO',initialOpen:false},
            el('p',{},locked?'Для зміни SEO підготуйте окрему редакцію. Публічні метадані не змінюються до apply.':'Порожні поля: Title із заголовка, Description зі вступу/тексту, зображення з головного або загального. До Title додається Offside.'),
            el(wp.components.TextControl,{label:'SEO Title',value:p.meta._offside_seo_title||'',disabled:locked,onChange:v=>change('_offside_seo_title',v)}),
            el(wp.components.TextareaControl,{label:'Meta Description',value:p.meta._offside_seo_description||'',disabled:locked,onChange:v=>change('_offside_seo_description',v)}),
            el('p',{},'Соціальне зображення: '+(p.meta._offside_seo_image||'за замовчуванням')),
            el(wp.blockEditor.MediaUploadCheck,null,el(wp.blockEditor.MediaUpload,{allowedTypes:['image'],value:p.meta._offside_seo_image||0,onSelect:m=>change('_offside_seo_image',m.id),render:({open})=>el(wp.components.Button,{variant:'secondary',disabled:locked,onClick:open},'Обрати соціальне зображення')})),
            !!p.meta._offside_seo_image&&el(wp.components.Button,{variant:'tertiary',disabled:locked,onClick:()=>change('_offside_seo_image',0)},'Використати типове зображення'),
            p.type!=='page'&&el('p',{},'Title, Description і соціальне зображення проходять погодження разом із текстом.')
        );
    }
    wp.plugins.registerPlugin('offside-seo',{render:Panel});
})(window.wp);
