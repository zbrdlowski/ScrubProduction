/* Shared read-only creator avatar for saved products and transfers. */
(function () {
'use strict';
const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function t(key,values={}){
 const cfg=window.productBuilderConfig||{},text=cfg.language==='sk'?(cfg.translations?.[key]??key):key;
 return text.replace(/\{(\w+)\}/g,(match,key)=>Object.hasOwn(values,key)?String(values[key]):match);
}
window.productBuilderOwnerAvatar=function(row){
 const name=String(row.owner_name||'').trim(),id=Number(row.created_by);
 const label=name||(id>0?t('Employee #{id}',{id}):t('Unknown owner'));
 const initials=name?name.split(/\s+/u).slice(0,2).map(part=>Array.from(part)[0]).join('').toLocaleUpperCase():'?';
 const title=t('Owner: {name}',{name:label});
 const photo=String(row.owner_photo||'').trim().replace(/\\/g,'/'),parts=photo.split('/');
 // Employee photos are local files under images/, never remote URLs or parent paths.
 const safePhoto=photo&&!/[:\u0000-\u001f]/.test(photo)&&parts.every(part=>part&&part!=='.'&&part!=='..');
 return '<span class="pb-owner-avatar" role="img" aria-label="'+esc(title)+'" title="'+esc(title)+'"><span data-pb-owner-initials aria-hidden="true"'+(safePhoto?' hidden':'')+'>'+esc(initials)+'</span>'+
  (safePhoto?'<img data-pb-owner-photo src="images/'+esc(parts.map(encodeURIComponent).join('/'))+'" alt="" aria-hidden="true" loading="lazy">':'')+'</span>';
};
document.addEventListener('error',event=>{
 const image=event.target;
 if(image instanceof HTMLImageElement&&image.hasAttribute('data-pb-owner-photo')){
  const initials=image.parentElement?.querySelector('[data-pb-owner-initials]');
  if(initials)initials.hidden=false;
  image.remove();
 }
},true);
})();
