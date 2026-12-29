import{d as be,I as ve,m as $e}from"./mountPage-COM_i1oU.js";import{r as h,u as xe,o as d,c as w,a as x,b as l,d as e,n as L,e as _,f as ke,g as R,t as b,h as M,F as B,i as F,w as $,j as i,k as he,l as we,m as Ce}from"./DateField.vue_vue_type_style_index_0_lang-DAYnEhjI.js";import{_ as Pe,a as O}from"./EditSidePanel-DI_z9PF3.js";import{_ as Se}from"./CodeEditor-CFpQr4Yf.js";import{_ as W}from"./TextField-GDUUkgwv.js";import{_ as Ae}from"./CheckboxField-BygefLaX.js";import{_ as Te}from"./SlugField-C8UAleg7.js";import{_ as qe}from"./MediaPicker-CSmakOeT.js";import{u as De}from"./useSavedState-DO1eTv0Z.js";import{u as Ee}from"./useApi-DRqrNxaP.js";import{b as Me,c as Re}from"./aiBridge-BgHNKM6U.js";import{g as G,u as Ve}from"./useCmsUrl-idEIreEc.js";import{C as P}from"./check-C99dLEUc.js";import{C as S,G as Ue,a as Be}from"./lucide-vue-next-CEpaqApE.js";import{_ as q}from"./Accordion-B0G32X8w.js";import{u as Fe}from"./useUnsavedChanges-DtcpnVaq.js";import{u as ze}from"./useConfirm-Bq84ru_m.js";import{S as Ie}from"./zap-CrYZE90m.js";import"./save-BloaAkGI.js";import"./trash-2-t3KomNgL.js";import"./useOverlay-Be-NKeW0.js";import"./preload-helper-I4rgV-VL.js";import"./transliterate-CfUtte1u.js";import"./refresh-cw-BlN_-Q2o.js";import"./Drawer-BPv0bCDk.js";import"./MediaManager-59nbEDj9.js";import"./chevron-down-DvieHsAh.js";import"./chevron-right-BZzWZoyo.js";import"./image-CvlqOaCP.js";import"./ruler-DwcK9zma.js";import"./plus-B5kajhK2.js";import"./formatters-CTg7dUPL.js";import"./upload-BQdSJ42T.js";import"./file-CiIKKJkq.js";import"./search-CjHtPcRq.js";import"./file-text-DspJ86iU.js";import"./aiBase-1FZSIQZQ.js";import"./inbox-C1jQn_jw.js";import"./arrow-left-right-h02j2qg4.js";import"./bot-DuzPhV00.js";import"./undo-2-C_YEffmr.js";import"./plug-1-DQsBeu.js";import"./external-link-CIv1yWCL.js";import"./package-XLY6syJv.js";import"./scroll-text-CavjSJUA.js";import"./wallet-ByBc9UBe.js";const H=be("actionEditor",()=>{const v=h(null),s=h([]),o=h({name:"",slug:"",description:"",code:"",screen:null,allow_http:!1}),r=h({}),k=h(null),u=h(null),p=h(320),m=h(!1),t=h(!1),n=h(360),T=h(!1),A=h(!1),{isDirty:D,snapshot:f,markSaved:c}=De(()=>o.value);function a(y){v.value=y.action,s.value=y.globalFieldDefinitions||[],o.value={name:y.action?.name||"",slug:y.action?.slug||"",description:y.action?.description||"",code:y.action?.code||y.defaultCode||"",screen:y.action?.screen?.id??y.action?.screen??null,allow_http:y.action?.allow_http??!1},k.value=null,u.value=null,A.value=!1,c(),r.value={},g()}function g(){try{const y=localStorage.getItem("action_editor_side_panel_width");if(y){const C=parseInt(y,10);C>=250&&C<=800&&(p.value=C)}const E=localStorage.getItem("action_editor_docs_panel_width");if(E){const C=parseInt(E,10);C>=250&&C<=800&&(n.value=C)}}catch{}}function V(){try{localStorage.setItem("action_editor_side_panel_width",String(p.value)),localStorage.setItem("action_editor_docs_panel_width",String(n.value))}catch{}}function ne(y){k.value=k.value===y?null:y}function ae(){k.value=null}function se(y){u.value=u.value===y?null:y}function ie(){u.value=null}function ce(y){p.value=Math.max(250,Math.min(y,window.innerWidth*.5)),V()}function de(){t.value=!t.value}function re(){t.value=!1}function pe(y){n.value=Math.max(250,Math.min(y,window.innerWidth*.4)),V()}const{post:ue,put:me,del:_e}=Ee(),z=xe();async function ye(){if(A.value)return;const y=f();A.value=!0,r.value={};try{const E={name:o.value.name,slug:o.value.slug,description:o.value.description,code:o.value.code,screen:o.value.screen,allow_http:o.value.allow_http};if(v.value?.id){const C=Me();await me(`/api/cms/actions/${v.value.id}`,E,C.options),C.done()}else{const C=await ue("/api/cms/actions",E),I=C?.data||C;if(I?.id){c(y),window.location.href=G(`/actions/${I.id}/edit`);return}}c(y),z.success("Action сохранён")}catch(E){E.errors&&(r.value=E.errors,["name","slug"].some(I=>r.value[I])&&!u.value&&(u.value="main")),z.error("Ошибка при сохранении")}finally{A.value=!1}}async function fe(){if(v.value?.id)try{await _e(`/api/cms/actions/${v.value.id}`),z.success("Action удалён"),window.location.href=G("/actions")}catch{z.error("Ошибка удаления")}}function ge(){v.value=null,s.value=[],o.value={name:"",slug:"",description:"",code:"",screen:null,allow_http:!1},r.value={},k.value=null,u.value=null,p.value=320,m.value=!1,t.value=!1,n.value=360,T.value=!1,A.value=!1,c()}return{$reset:ge,action:v,globalFieldDefinitions:s,form:o,errors:r,activeMegaMenu:k,activeSidePanel:u,sidePanelWidth:p,isSidePanelResizing:m,isDocsPanelOpen:t,docsPanelWidth:n,isDocsPanelResizing:T,isSaving:A,isDirty:D,init:a,toggleMegaMenu:ne,closeMegaMenu:ae,toggleSidePanel:se,closeSidePanel:ie,setSidePanelWidth:ce,toggleDocsPanel:de,closeDocsPanel:re,setDocsPanelWidth:pe,saveAction:ye,deleteAction:fe}}),Le={class:"action-main-fields"},He={key:0,class:"action-main-fields__endpoint"},Oe={class:"action-main-fields__endpoint-row"},We=["value"],Ge={key:1,class:"action-main-fields__source"},Ke={class:"action-main-fields__source-badge"},Ne={__name:"ActionMainFields",setup(v){const s=H(),o=M(()=>s.form.slug?`/action/${s.form.slug}`:""),r=h(!1);function k(){if(!o.value)return;const u=window.location.origin+o.value;navigator.clipboard.writeText(u).then(()=>{r.value=!0,setTimeout(()=>{r.value=!1},1500)})}return(u,p)=>(d(),w("div",Le,[x(W,{modelValue:l(s).form.name,"onUpdate:modelValue":p[0]||(p[0]=m=>l(s).form.name=m),label:"Название",required:"",error:l(s).errors.name,placeholder:"get_latest_posts"},null,8,["modelValue","error"]),x(Te,{modelValue:l(s).form.slug,"onUpdate:modelValue":p[1]||(p[1]=m=>l(s).form.slug=m),"source-value":l(s).form.name,error:l(s).errors.slug},null,8,["modelValue","source-value","error"]),x(W,{modelValue:l(s).form.description,"onUpdate:modelValue":p[2]||(p[2]=m=>l(s).form.description=m),label:"Описание",type:"textarea",rows:3,placeholder:"Описание того, что делает этот action..."},null,8,["modelValue"]),x(qe,{modelValue:l(s).form.screen,"onUpdate:modelValue":p[3]||(p[3]=m=>l(s).form.screen=m),label:"Скриншот",type:"image"},null,8,["modelValue"]),x(Ae,{modelValue:l(s).form.allow_http,"onUpdate:modelValue":p[4]||(p[4]=m=>l(s).form.allow_http=m),label:"Доступен по HTTP"},null,8,["modelValue"]),l(s).form.allow_http&&l(s).form.slug?(d(),w("div",He,[p[5]||(p[5]=e("label",{class:"action-main-fields__endpoint-label"},"Эндпоинт",-1)),e("div",Oe,[e("input",{type:"text",value:o.value,readonly:"",class:"action-main-fields__endpoint-input"},null,8,We),e("button",{type:"button",class:L(["action-main-fields__endpoint-copy",r.value?"action-main-fields__endpoint-copy--success":"action-main-fields__endpoint-copy--idle"]),title:"Скопировать URL",onClick:k},[(d(),_(ke(r.value?l(P):l(S)),{class:"icon-4"}))],2)])])):R("",!0),l(s).action?.source?(d(),w("div",Ge,[p[6]||(p[6]=e("span",{class:"action-main-fields__source-label"},"Источник:",-1)),e("span",Ke,b(l(s).action.source),1)])):R("",!0)]))}},Qe={class:"variables-panel"},je={key:0,class:"variables-panel__section-count"},Xe={class:"variables-panel__section-body"},Je={key:0,class:"variables-panel__items"},Ye=["onClick","onDragstart"],Ze={class:"list-item-min__code"},et={key:0,class:"list-item-min__type"},tt={class:"list-item-min__name"},ot={class:"list-item-min__action"},lt={__name:"ActionVariablesPanel",setup(v){const s=H(),o=h({0:!0,1:!0,2:!1,3:!1,4:!1}),r=h(null);async function k(f,c){try{await navigator.clipboard.writeText(c),r.value=f,setTimeout(()=>{r.value=null},2e3)}catch{const a=document.createElement("textarea");a.value=c,document.body.appendChild(a),a.select(),document.execCommand("copy"),document.body.removeChild(a),r.value=f,setTimeout(()=>{r.value=null},2e3)}}function u(f,c){f.dataTransfer.setData("text/plain",c),f.dataTransfer.setData("application/x-action-variable",""),f.dataTransfer.effectAllowed="copy"}const p=[{code:"$context->page",desc:"Объект Page",type:"Page"},{code:"$context->request",desc:"HTTP-запрос",type:"Request"},{code:"$context->global",desc:"Глобальные поля",type:"array"},{code:"$context->blockData",desc:"Данные полей блока",type:"array"},{code:"$result",desc:"Результат (возвращаемое значение)",type:"mixed"}],m=[{code:"$context->page->title",desc:"Заголовок страницы",type:"string"},{code:"$context->page->url",desc:"URL страницы",type:"string"},{code:"$context->page->slug",desc:"Slug страницы",type:"string"},{code:"$context->page->seo_data",desc:"SEO-данные",type:"array"},{code:"$context->page->img",desc:"Изображение страницы",type:"File|null"},{code:"$context->page->status",desc:"Статус публикации",type:"string"},{code:"$context->page->views",desc:"Количество просмотров",type:"int"},{code:"$context->page->parent",desc:"Родительская страница",type:"Page|null"},{code:"$context->page->children",desc:"Дочерние страницы",type:"Collection"}],t=[{code:"$context->request->get('key')",desc:"Получить параметр",type:"mixed"},{code:"$context->request->input('key')",desc:"Получить input",type:"mixed"},{code:"$context->request->all()",desc:"Все параметры",type:"array"},{code:"$context->request->has('key')",desc:"Проверка наличия",type:"bool"},{code:"$context->request->query('key')",desc:"Query-параметр",type:"mixed"},{code:"$context->request->boolean('key')",desc:"Boolean-параметр",type:"bool"}],n=M(()=>s.globalFieldDefinitions.map(f=>({code:`$context->global['${f.key}']`,desc:f.name||f.key,type:f.type||"mixed"}))),T=[{code:"$context->blockData['fieldKey']",desc:"Значение поля блока",type:"mixed"}],A=M(()=>[{index:0,title:"Контекст",items:p,prefix:"ctx",alwaysShow:!0},{index:1,title:"Страница",items:m,prefix:"page",alwaysShow:!0},{index:2,title:"Запрос",items:t,prefix:"req",alwaysShow:!0},{index:3,title:"Глобальные поля",items:n.value,prefix:"g"},{index:4,title:"Данные блока",items:T,prefix:"bd",alwaysShow:!0}]),D=M(()=>A.value.filter(f=>f.alwaysShow||f.items.length>0));return(f,c)=>(d(),w("div",Qe,[(d(!0),w(B,null,F(D.value,a=>(d(),_(q,{key:a.index,expanded:o.value[a.index],"onUpdate:expanded":g=>o.value[a.index]=g},{trigger:$(()=>[i(b(a.title)+" ",1),a.items.length?(d(),w("span",je,"("+b(a.items.length)+")",1)):R("",!0)]),default:$(()=>[e("div",Xe,[a.items.length?(d(),w("div",Je,[(d(!0),w(B,null,F(a.items,g=>(d(),w("div",{key:g.code,draggable:"true",class:"list-item-min",onClick:V=>k(a.prefix+"-"+g.code,g.code),onDragstart:V=>u(V,g.code)},[x(l(Ue),{class:"list-item-min__drag"}),e("code",Ze,b(g.code),1),g.type?(d(),w("span",et,b(g.type),1)):R("",!0),e("span",tt,b(g.desc),1),e("span",ot,[r.value===a.prefix+"-"+g.code?(d(),_(l(P),{key:0,class:"list-item-min__action-icon--success"})):(d(),_(l(S),{key:1,class:"list-item-min__action-icon"}))])],40,Ye))),128))])):R("",!0)])]),_:2},1032,["expanded","onUpdate:expanded"]))),128))]))}},nt={class:"docs-panel"},at={class:"docs-panel__code-block"},st={class:"docs-panel__code-block"},it={class:"docs-panel__code-block"},ct={class:"docs-panel__code-block"},dt={class:"docs-panel__code-block"},rt={class:"docs-panel__table"},pt={class:"docs-panel__table-tbody"},ut={class:"docs-panel__table-td"},mt={class:"docs-panel__inline-code"},_t={class:"docs-panel__table-td"},yt={class:"docs-panel__table"},ft={class:"docs-panel__table-tbody"},gt={class:"docs-panel__table-td"},bt={class:"docs-panel__inline-code"},vt={class:"docs-panel__table-td"},$t={class:"docs-panel__code-block"},xt={class:"docs-panel__code-block"},kt={class:"docs-panel__code-block"},ht={class:"docs-panel__code-block"},wt={class:"docs-panel__code-block"},Ct={class:"docs-panel__code-block"},Pt={class:"docs-panel__code-block"},St={class:"docs-panel__table"},At={class:"docs-panel__table-tbody"},Tt={class:"docs-panel__table-td"},qt={class:"docs-panel__inline-code"},Dt={class:"docs-panel__table-td docs-panel__table-td--nowrap docs-panel__table-td--muted",style:{"font-family":"var(--font-mono)","font-size":"10px"}},Et={class:"docs-panel__table-td"},K=`storage/cms/actions/
  my-action.php         -- PHP-класс действия

app/Actions/
  MyAction.php          -- код разработчика (приоритет выше)`,N=`<?php

namespace App\\Actions;

use Templite\\Cms\\Contracts\\ActionContext;
use Templite\\Cms\\Contracts\\BlockActionInterface;

class MyAction implements BlockActionInterface
{
    /**
     * Входные параметры — генерируют UI-форму в админке
     * при привязке действия к блоку.
     *
     * @return array<string, array>
     */
    public function params(): array
    {
        return [
            // 'limit' => ['type' => 'number', 'label' => 'Количество', 'default' => 10],
        ];
    }

    /**
     * Описание возвращаемых данных — подсказки в редакторе
     * кода блока и документация.
     *
     * @return array<string, array{type: string, description: string}>
     */
    public function returns(): array
    {
        return [
            // 'items' => ['type' => 'Collection<Page>', 'description' => 'Список страниц'],
        ];
    }

    /**
     * CSRF-проверка при HTTP-вызове (/action/{slug}).
     *
     * true  — POST-запросы требуют _token (формы на своём сайте)
     * false — без CSRF (внешние вызовы, webhook, fetch с другого домена)
     *
     * При отключении действует throttle + honeypot.
     */
    public function csrfEnabled(): bool
    {
        return true;
    }

    /**
     * Основная логика действия.
     *
     * @param  array          $params   Параметры из params()
     * @param  ActionContext  $context  Контекст: page, request, global, blockData
     * @return array  Данные для Blade-шаблона блока
     */
    public function handle(array $params, ActionContext $context): array
    {
        return [];
    }
}`,Q=`// ActionContext -- объект контекста, передаётся вторым аргументом в handle()

$context->page        // Page      -- текущая страница
$context->request     // Request   -- HTTP-запрос
$context->global      // array     -- глобальные поля (key => value)
$context->blockData   // array     -- данные текущего блока (значения полей)`,j=`// Свойства $context->page (модель Page)
$context->page->id
$context->page->title
$context->page->slug
$context->page->full_url       // полный путь (/catalog/item)
$context->page->parent_id
$context->page->page_type_id
$context->page->is_published
$context->page->seo_data['title'] ?? null        // SEO title
$context->page->seo_data['description'] ?? null  // SEO description
$context->page->created_at
$context->page->updated_at`,X=`// Свойства $context->request (HTTP-запрос)
$context->request->query('page')      // GET-параметр ?page=2
$context->request->query('search')    // GET-параметр ?search=...
$context->request->all()              // все параметры
$context->request->ip()               // IP клиента
$context->request->url()              // текущий URL`,J=`public function params(): array
{
    return [
        'page_type' => [
            'type' => 'select',
            'label' => 'Тип страницы',
            'options' => 'page_types',
            'required' => true,
        ],
        'limit' => [
            'type' => 'number',
            'label' => 'Количество',
            'default' => 10,
        ],
        'order_by' => [
            'type' => 'select',
            'label' => 'Сортировка',
            'options' => [
                'created_at' => 'По дате',
                'title' => 'По названию',
                'order' => 'По порядку',
            ],
            'default' => 'created_at',
        ],
        'show_unpublished' => [
            'type' => 'checkbox',
            'label' => 'Показывать неопубликованные',
            'default' => false,
        ],
    ];
}`,Y=`public function returns(): array
{
    return [
        'items' => [
            'type' => 'Collection<Page>',
            'description' => 'Коллекция страниц',
        ],
        'total' => [
            'type' => 'int',
            'description' => 'Общее количество',
        ],
        'has_more' => [
            'type' => 'bool',
            'description' => 'Есть ли ещё страницы',
        ],
    ];
}`,Z=`public function handle(array $params, ActionContext $context): array
{
    $limit = $params['limit'] ?? 10;
    $orderBy = $params['order_by'] ?? 'created_at';

    $query = Page::where('is_published', true);

    // Фильтр по типу страницы
    if (!empty($params['page_type'])) {
        $query->where('page_type_id', $params['page_type']);
    }

    $total = $query->count();

    $items = $query
        ->orderBy($orderBy, 'desc')
        ->limit($limit)
        ->get();

    return [
        'items' => $items,
        'total' => $total,
        'has_more' => $total > $limit,
    ];
}`,ee=`// Пагинация через query-параметры
public function handle(array $params, ActionContext $context): array
{
    $perPage = $params['per_page'] ?? 12;
    $page = (int) $context->request->query('page', 1);

    $paginator = Page::where('is_published', true)
        ->orderBy('created_at', 'desc')
        ->paginate($perPage, ['*'], 'page', $page);

    return [
        'items' => $paginator->items(),
        'paginator' => $paginator,
    ];
}`,te=`// Дочерние страницы текущей
public function handle(array $params, ActionContext $context): array
{
    $children = Page::where('parent_id', $context->page->id)
        ->where('is_published', true)
        ->orderBy('order')
        ->get();

    return ['children' => $children];
}`,oe=`// Использование глобальных полей
public function handle(array $params, ActionContext $context): array
{
    $phone = $context->global['phone'] ?? '';
    $email = $context->global['email'] ?? '';
    $address = $context->global['address'] ?? '';

    return compact('phone', 'email', 'address');
}`,le=`{{-- В Blade-шаблоне блока данные доступны через $actions --}}
@foreach ($actions['my-action']['items'] as $item)
  <a href="{{ $item->full_url }}">{{ $item->title }}</a>
@endforeach

{{-- Пагинация --}}
@if (isset($actions['my-action']['paginator']))
  <x-cms::pagination :paginator="$actions['my-action']['paginator']" />
@endif`,Mt={__name:"ActionDocumentation",setup(v){const s=h([!0,!1,!1,!1,!1,!1,!1,!1]),o=h(null);async function r(m,t){try{await navigator.clipboard.writeText(t),o.value=m,setTimeout(()=>{o.value=null},2e3)}catch{const n=document.createElement("textarea");n.value=t,document.body.appendChild(n),n.select(),document.execCommand("copy"),document.body.removeChild(n),o.value=m,setTimeout(()=>{o.value=null},2e3)}}const k=[{type:"text",desc:"Текстовое поле"},{type:"number",desc:"Числовое поле"},{type:"select",desc:"Выпадающий список (options: массив или строка-источник)"},{type:"checkbox",desc:"Чекбокс (true/false)"},{type:"textarea",desc:"Многострочный текст"}],u=[{source:"page_types",desc:"Типы страниц"},{source:"blocks",desc:"Блоки"}],p=[{model:"Page",ns:"Templite\\Cms\\Models\\Page",desc:"Страницы"},{model:"Block",ns:"Templite\\Cms\\Models\\Block",desc:"Блоки"},{model:"Action",ns:"Templite\\Cms\\Models\\Action",desc:"Действия"},{model:"PageType",ns:"Templite\\Cms\\Models\\PageType",desc:"Типы страниц"},{model:"GlobalField",ns:"Templite\\Cms\\Models\\GlobalField",desc:"Глобальные поля"},{model:"Component",ns:"Templite\\Cms\\Models\\Component",desc:"Компоненты"}];return(m,t)=>(d(),w("div",nt,[x(q,{expanded:s.value[0],"onUpdate:expanded":t[1]||(t[1]=n=>s.value[0]=n)},{trigger:$(()=>[...t[20]||(t[20]=[i("Структура и источники",-1)])]),default:$(()=>[t[21]||(t[21]=e("p",null,"Action — PHP-класс с бизнес-логикой, привязываемый к блокам. Возвращает данные для Blade-шаблона.",-1)),e("div",at,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(K))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[0]||(t[0]=n=>r("structure",K))},[o.value==="structure"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])]),t[22]||(t[22]=e("div",null,[e("p",{class:"docs-panel__sub-label"},"Три источника (приоритет):"),e("ol",{class:"docs-panel__ordered-list"},[e("li",null,[e("code",{class:"docs-panel__inline-code"},"app/Actions/"),i(" — код разработчика (высший)")]),e("li",null,[e("code",{class:"docs-panel__inline-code"},"storage/cms/actions/"),i(" — из админки (средний)")]),e("li",null,[e("code",{class:"docs-panel__inline-code"},"vendor/"),i(" — из пакета (низший)")])])],-1))]),_:1},8,["expanded"]),x(q,{expanded:s.value[1],"onUpdate:expanded":t[3]||(t[3]=n=>s.value[1]=n)},{trigger:$(()=>[...t[23]||(t[23]=[i("Контракт (интерфейс)",-1)])]),default:$(()=>[t[24]||(t[24]=e("p",null,[i("Каждый Action обязан реализовать "),e("code",{class:"docs-panel__inline-code"},"BlockActionInterface"),i(":")],-1)),t[25]||(t[25]=e("table",{class:"docs-panel__table"},[e("thead",null,[e("tr",{class:"docs-panel__table-header-row"},[e("th",{class:"docs-panel__table-th"},"Метод"),e("th",{class:"docs-panel__table-th"},"Назначение")])]),e("tbody",{class:"docs-panel__table-tbody"},[e("tr",null,[e("td",{class:"docs-panel__table-td"},[e("code",{class:"docs-panel__inline-code"},"params()")]),e("td",{class:"docs-panel__table-td"},"Входные параметры (UI формы в админке при привязке к блоку)")]),e("tr",null,[e("td",{class:"docs-panel__table-td"},[e("code",{class:"docs-panel__inline-code"},"returns()")]),e("td",{class:"docs-panel__table-td"},"Описание возвращаемых данных (подсказки в редакторе)")]),e("tr",null,[e("td",{class:"docs-panel__table-td"},[e("code",{class:"docs-panel__inline-code"},"csrfEnabled()")]),e("td",{class:"docs-panel__table-td"},[i("CSRF при HTTP-вызове: "),e("code",{class:"docs-panel__inline-code"},"true"),i(" — требует _token, "),e("code",{class:"docs-panel__inline-code"},"false"),i(" — без CSRF")])]),e("tr",null,[e("td",{class:"docs-panel__table-td"},[e("code",{class:"docs-panel__inline-code"},"handle()")]),e("td",{class:"docs-panel__table-td"},"Основная логика (запросы, обработка, возврат данных)")])])],-1)),e("div",st,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(N))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[2]||(t[2]=n=>r("contract",N))},[o.value==="contract"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])])]),_:1},8,["expanded"]),x(q,{expanded:s.value[2],"onUpdate:expanded":t[7]||(t[7]=n=>s.value[2]=n)},{trigger:$(()=>[...t[26]||(t[26]=[i("ActionContext",-1)])]),default:$(()=>[t[27]||(t[27]=e("p",null,[i("Контекст передаётся вторым аргументом в "),e("code",{class:"docs-panel__inline-code"},"handle()"),i(":")],-1)),e("div",it,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(Q))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[4]||(t[4]=n=>r("context",Q))},[o.value==="context"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])]),t[28]||(t[28]=e("p",{class:"docs-panel__sub-label"},"Свойства страницы:",-1)),e("div",ct,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(j))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[5]||(t[5]=n=>r("ctx-page",j))},[o.value==="ctx-page"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])]),t[29]||(t[29]=e("p",{class:"docs-panel__sub-label"},"HTTP-запрос:",-1)),e("div",dt,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(X))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[6]||(t[6]=n=>r("ctx-request",X))},[o.value==="ctx-request"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])])]),_:1},8,["expanded"]),x(q,{expanded:s.value[3],"onUpdate:expanded":t[9]||(t[9]=n=>s.value[3]=n)},{trigger:$(()=>[...t[30]||(t[30]=[i("Параметры (params)",-1)])]),default:$(()=>[t[32]||(t[32]=e("p",null,[i("Метод "),e("code",{class:"docs-panel__inline-code"},"params()"),i(" определяет поля настройки при привязке к блоку:")],-1)),e("table",rt,[t[31]||(t[31]=e("thead",null,[e("tr",{class:"docs-panel__table-header-row"},[e("th",{class:"docs-panel__table-th"},"Тип"),e("th",{class:"docs-panel__table-th"},"Описание")])],-1)),e("tbody",pt,[(d(),w(B,null,F(k,n=>e("tr",{key:n.type},[e("td",ut,[e("code",mt,b(n.type),1)]),e("td",_t,b(n.desc),1)])),64))])]),t[33]||(t[33]=e("p",{class:"docs-panel__sub-label"},"Источники для select:",-1)),e("table",yt,[e("tbody",ft,[(d(),w(B,null,F(u,n=>e("tr",{key:n.source},[e("td",gt,[e("code",bt,"'"+b(n.source)+"'",1)]),e("td",vt,b(n.desc),1)])),64))])]),t[34]||(t[34]=e("p",{class:"docs-panel__sub-label"},"Ключи параметра:",-1)),t[35]||(t[35]=e("ul",{class:"docs-panel__list"},[e("li",null,[e("code",{class:"docs-panel__inline-code"},"type"),i(" — тип поля (обязательный)")]),e("li",null,[e("code",{class:"docs-panel__inline-code"},"label"),i(" — название в админке")]),e("li",null,[e("code",{class:"docs-panel__inline-code"},"default"),i(" — значение по умолчанию")]),e("li",null,[e("code",{class:"docs-panel__inline-code"},"required"),i(" — обязательность (true/false)")]),e("li",null,[e("code",{class:"docs-panel__inline-code"},"options"),i(" — варианты для select")])],-1)),e("div",$t,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(J))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[8]||(t[8]=n=>r("params",J))},[o.value==="params"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])])]),_:1},8,["expanded"]),x(q,{expanded:s.value[4],"onUpdate:expanded":t[11]||(t[11]=n=>s.value[4]=n)},{trigger:$(()=>[...t[36]||(t[36]=[i("Возвращаемые данные (returns)",-1)])]),default:$(()=>[t[37]||(t[37]=e("p",null,[i("Метод "),e("code",{class:"docs-panel__inline-code"},"returns()"),i(" описывает данные для подсказок в редакторе блока:")],-1)),e("div",xt,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(Y))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[10]||(t[10]=n=>r("returns",Y))},[o.value==="returns"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])])]),_:1},8,["expanded"]),x(q,{expanded:s.value[5],"onUpdate:expanded":t[16]||(t[16]=n=>s.value[5]=n)},{trigger:$(()=>[...t[38]||(t[38]=[i("Примеры handle()",-1)])]),default:$(()=>[t[39]||(t[39]=e("p",{class:"docs-panel__sub-label"},"Список страниц с фильтрацией:",-1)),e("div",kt,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(Z))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[12]||(t[12]=n=>r("handle",Z))},[o.value==="handle"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])]),t[40]||(t[40]=e("p",{class:"docs-panel__sub-label"},"Пагинация:",-1)),e("div",ht,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(ee))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[13]||(t[13]=n=>r("handle-pag",ee))},[o.value==="handle-pag"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])]),t[41]||(t[41]=e("p",{class:"docs-panel__sub-label"},"Дочерние страницы:",-1)),e("div",wt,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(te))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[14]||(t[14]=n=>r("handle-children",te))},[o.value==="handle-children"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])]),t[42]||(t[42]=e("p",{class:"docs-panel__sub-label"},"Глобальные поля:",-1)),e("div",Ct,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(oe))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[15]||(t[15]=n=>r("handle-globals",oe))},[o.value==="handle-globals"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])])]),_:1},8,["expanded"]),x(q,{expanded:s.value[6],"onUpdate:expanded":t[18]||(t[18]=n=>s.value[6]=n)},{trigger:$(()=>[...t[43]||(t[43]=[i("Использование в Blade",-1)])]),default:$(()=>[t[44]||(t[44]=e("p",null,[i("Данные Action доступны в шаблоне блока через "),e("code",{class:"docs-panel__inline-code"},"$actions['slug']"),i(":")],-1)),e("div",Pt,[e("pre",{class:"docs-panel__code-pre"},[e("code",null,b(le))]),e("button",{type:"button",class:"docs-panel__code-copy",title:"Копировать",onClick:t[17]||(t[17]=n=>r("blade",le))},[o.value==="blade"?(d(),_(l(P),{key:0,class:"icon-3h icon-check-green"})):(d(),_(l(S),{key:1,class:"icon-3h"}))])]),t[45]||(t[45]=e("ul",{class:"docs-panel__list"},[e("li",null,[e("code",{class:"docs-panel__inline-code"},"$actions"),i(" — массив всех привязанных Actions")]),e("li",null,[i("Ключ — slug действия (например "),e("code",{class:"docs-panel__inline-code"},"'my-action'"),i(")")]),e("li",null,[i("Значение — массив, возвращённый из "),e("code",{class:"docs-panel__inline-code"},"handle()")])],-1))]),_:1},8,["expanded"]),x(q,{expanded:s.value[7],"onUpdate:expanded":t[19]||(t[19]=n=>s.value[7]=n)},{trigger:$(()=>[...t[46]||(t[46]=[i("Разрешённые модели",-1)])]),default:$(()=>[t[48]||(t[48]=e("p",null,"Код Actions проходит серверную валидацию. Разрешены только модели из whitelist:",-1)),e("table",St,[t[47]||(t[47]=e("thead",null,[e("tr",{class:"docs-panel__table-header-row"},[e("th",{class:"docs-panel__table-th"},"Модель"),e("th",{class:"docs-panel__table-th"},"Namespace"),e("th",{class:"docs-panel__table-th"},"Описание")])],-1)),e("tbody",At,[(d(),w(B,null,F(p,n=>e("tr",{key:n.model},[e("td",Tt,[e("code",qt,b(n.model),1)]),e("td",Dt,b(n.ns),1),e("td",Et,b(n.desc),1)])),64))])]),t[49]||(t[49]=e("ul",{class:"docs-panel__list"},[e("li",null,[i("Модели из "),e("code",{class:"docs-panel__inline-code"},"App\\Models\\*"),i(" тоже разрешены")]),e("li",null,[i("Стандартные классы: "),e("code",{class:"docs-panel__inline-code"},"stdClass"),i(", "),e("code",{class:"docs-panel__inline-code"},"Carbon"),i(", "),e("code",{class:"docs-panel__inline-code"},"Collection")]),e("li",null,[i("Laravel-хелперы: "),e("code",{class:"docs-panel__inline-code"},"collect()"),i(", "),e("code",{class:"docs-panel__inline-code"},"optional()"),i(", "),e("code",{class:"docs-panel__inline-code"},"cache()"),i(", "),e("code",{class:"docs-panel__inline-code"},"now()")]),e("li",null,[i("Запрещены: "),e("code",{class:"docs-panel__inline-code docs-panel__inline-code--danger"},"eval"),i(", "),e("code",{class:"docs-panel__inline-code docs-panel__inline-code--danger"},"exec"),i(", "),e("code",{class:"docs-panel__inline-code docs-panel__inline-code--danger"},"system"),i(", "),e("code",{class:"docs-panel__inline-code docs-panel__inline-code--danger"},"file_get_contents"),i(", "),e("code",{class:"docs-panel__inline-code docs-panel__inline-code--danger"},"include/require")])],-1))]),_:1},8,["expanded"])]))}};function Rt({getParams:v,getGlobalFields:s}){const o=[{label:"title",detail:"string",info:"Заголовок страницы"},{label:"url",detail:"string",info:"URL страницы"},{label:"slug",detail:"string",info:"Slug страницы"},{label:"seo_data",detail:"array",info:"SEO-данные"},{label:"img",detail:"File|null",info:"Изображение"},{label:"status",detail:"string",info:"Статус (active/draft)"},{label:"views",detail:"int",info:"Количество просмотров"},{label:"parent",detail:"Page|null",info:"Родительская страница"},{label:"children",detail:"Collection",info:"Дочерние страницы"}],r=[{label:"get('key')",detail:"mixed",info:"Получить параметр"},{label:"input('key')",detail:"mixed",info:"Получить input"},{label:"all()",detail:"array",info:"Все данные запроса"},{label:"has('key')",detail:"bool",info:"Проверка наличия"},{label:"query('key')",detail:"mixed",info:"Query-параметр"},{label:"post('key')",detail:"mixed",info:"POST-параметр"},{label:"boolean('key')",detail:"bool",info:"Boolean-параметр"}],k=[{label:"page",detail:"Page",info:"Текущая страница"},{label:"request",detail:"Request",info:"HTTP-запрос"},{label:"global",detail:"array",info:"Глобальные поля"},{label:"blockData",detail:"array",info:"Данные полей блока"}];return u=>{const p=u.state.doc.lineAt(u.pos),m=p.text.slice(0,u.pos-p.from),t=m.match(/\$context->request->(\w*)$/);if(t){const c=t[1];return{from:u.pos-c.length,options:r.map(a=>({label:a.label,type:"method",detail:a.detail,info:a.info}))}}const n=m.match(/\$context->page->(\w*)$/);if(n){const c=n[1];return{from:u.pos-c.length,options:o.map(a=>({label:a.label,type:"property",detail:a.detail,info:a.info}))}}const T=m.match(/\$context->global\['([^']*)$/);if(T){const c=T[1],a=s();return{from:u.pos-c.length,options:a.map(g=>({label:g.key,type:"variable",detail:g.type||"mixed",info:g.name||g.key,apply:g.key+"']"}))}}const A=m.match(/\$context->(\w*)$/);if(A){const c=A[1];return{from:u.pos-c.length,options:k.map(a=>({label:a.label,type:"property",detail:a.detail,info:a.info}))}}const D=m.match(/\$params\['([^']*)$/);if(D){const c=D[1],a=v();return{from:u.pos-c.length,options:a.filter(g=>g.key.trim()).map(g=>({label:g.key,type:"variable",detail:g.type||"mixed",info:g.description||g.key,apply:g.key+"']"}))}}const f=m.match(/\$(\w*)$/);if(f){const c=f[1];return{from:u.pos-c.length,options:[{label:"params",type:"variable",detail:"array",info:"Входные параметры action"},{label:"context",type:"variable",detail:"ActionContext",info:"Контекст выполнения (page, request, global, blockData)"}]}}return null}}const U="templite:ai:";function Vt(v){return{kind:"action",dirty:!!(v.isDirty||v.isSaving),action_id:v.action?.id??null,code:{php:v.form?.code??""}}}function Ut(v){const s=()=>({type:"action",id:v.action?.id}),o=({op:p,payload:m})=>{if(p!=="update_action_code"||m.action_id!==v.action?.id||typeof m.code!="string")return!1;v.form.code=m.code},r=()=>{window.dispatchEvent(new CustomEvent(`${U}snapshot`,{detail:Vt(v)}))},k=Re(s,o),u=p=>k.accept(p.detail);return window.addEventListener(`${U}request-snapshot`,r),window.addEventListener(`${U}apply-op`,u),()=>{window.removeEventListener(`${U}request-snapshot`,r),window.removeEventListener(`${U}apply-op`,u),k.dispose()}}const Bt={class:"action-workspace__editor"},Ft={__name:"Edit",props:{action:{type:Object,default:null},defaultCode:{type:String,default:""},globalFieldDefinitions:{type:Array,default:()=>[]}},setup(v){const s=v,o=H(),{confirm:r}=ze(),{cmsUrl:k}=Ve();let u=null;function p(f){(f.ctrlKey||f.metaKey)&&f.key==="s"&&(f.preventDefault(),o.isSaving||o.saveAction())}he(()=>{o.init(s),window.addEventListener("keydown",p),u=Ut(o)}),we(()=>{window.removeEventListener("keydown",p),u?.(),o.$reset()}),Fe(M(()=>o.isDirty));const m=[{key:"main",label:"Основные",icon:Ie},{key:"vars",label:"Переменные",icon:Be}];async function t(){await r({title:"Удалить Action?",message:`"${o.form.name}" будет удалён.`,variant:"danger",confirmText:"Удалить"})&&o.deleteAction()}const n=M(()=>({main:"Основные",vars:"Переменные"})[o.activeSidePanel]||""),T=M(()=>o.activeSidePanel?`${o.sidePanelWidth+4}px`:"0px"),A=M(()=>o.isDocsPanelOpen?`${o.docsPanelWidth+4}px`:"0px"),D=Rt({getParams:()=>o.form.params,getGlobalFields:()=>o.globalFieldDefinitions});return(f,c)=>(d(),w("div",null,[x(Pe,{"back-url":l(k)("/actions"),title:l(o).form.name||"Action",tabs:m,"active-tab":l(o).activeSidePanel,"is-dirty":l(o).isDirty,"is-saving":l(o).isSaving,onTabChange:c[1]||(c[1]=a=>l(o).toggleSidePanel(a)),onSave:c[2]||(c[2]=a=>l(o).saveAction()),onDelete:t},{controls:$(()=>[e("button",{type:"button",class:L(["submenu__toggle",l(o).isDocsPanelOpen?"submenu__toggle--active":"submenu__toggle--inactive"]),title:"Документация",onClick:c[0]||(c[0]=a=>l(o).toggleDocsPanel())},[x(l(ve),{class:"icon-4"})],2)]),_:1},8,["back-url","title","active-tab","is-dirty","is-saving"]),x(O,{open:!!l(o).activeSidePanel,title:n.value,width:l(o).sidePanelWidth,side:"left",onClose:c[3]||(c[3]=a=>l(o).closeSidePanel()),onResize:c[4]||(c[4]=a=>l(o).setSidePanelWidth(a)),onResizeStart:c[5]||(c[5]=a=>l(o).isSidePanelResizing=!0),onResizeEnd:c[6]||(c[6]=a=>l(o).isSidePanelResizing=!1)},{default:$(()=>[l(o).activeSidePanel==="main"?(d(),_(Ne,{key:0})):R("",!0),l(o).activeSidePanel==="vars"?(d(),_(lt,{key:1})):R("",!0)]),_:1},8,["open","title","width"]),x(O,{open:l(o).isDocsPanelOpen,title:"Документация",width:l(o).docsPanelWidth,side:"right",onClose:c[7]||(c[7]=a=>l(o).closeDocsPanel()),onResize:c[8]||(c[8]=a=>l(o).setDocsPanelWidth(a)),onResizeStart:c[9]||(c[9]=a=>l(o).isDocsPanelResizing=!0),onResizeEnd:c[10]||(c[10]=a=>l(o).isDocsPanelResizing=!1)},{default:$(()=>[x(Mt)]),_:1},8,["open","width"]),e("div",{class:L(["action-workspace",!(l(o).isSidePanelResizing||l(o).isDocsPanelResizing)&&"action-workspace--smooth"]),style:Ce({left:T.value,right:A.value})},[e("div",Bt,[x(Se,{modelValue:l(o).form.code,"onUpdate:modelValue":c[11]||(c[11]=a=>l(o).form.code=a),language:"php","full-height":"","completion-source":l(D)},null,8,["modelValue","completion-source"])])],6)]))}};$e(Ft);
