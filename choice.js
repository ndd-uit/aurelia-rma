document.querySelectorAll('select[name="kind"]#ar-kind').forEach(kind=>{
 const update=()=>kind.form.querySelectorAll('.ar-target').forEach(group=>{
  group.hidden=kind.value!=='exchange';
  group.querySelector('select').disabled=group.hidden;
 });
 kind.addEventListener('change',update);
 update();
});
