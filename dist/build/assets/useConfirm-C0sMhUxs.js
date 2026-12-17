import{j as c,r as s}from"./DateField.vue_vue_type_style_index_0_lang-DGnaIy1Q.js";/**
 * @license lucide-vue-next v0.378.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const f=c("LoaderCircleIcon",[["path",{d:"M21 12a9 9 0 1 1-6.219-8.56",key:"13zald"}]]),l=s({visible:!1,title:"",message:"",variant:"danger",confirmText:"Подтвердить",cancelText:"Отмена",icon:"AlertTriangle",loading:!1,resolve:null});function u(){function n(e={}){return new Promise(a=>{l.value={visible:!0,title:e.title||"Подтверждение",message:e.message||"",variant:e.variant||"danger",confirmText:e.confirmText||"Подтвердить",cancelText:e.cancelText||"Отмена",icon:e.icon||"AlertTriangle",loading:!1,resolve:a}})}function r(){var e,a;(a=(e=l.value).resolve)==null||a.call(e,!0),l.value.visible=!1}function i(){var e,a;(a=(e=l.value).resolve)==null||a.call(e,!1),l.value.visible=!1}function t(e){l.value.loading=e}return{state:l,confirm:n,handleConfirm:r,handleCancel:i,setLoading:t}}export{f as L,u};
