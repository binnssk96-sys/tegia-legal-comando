// Preselecciona el área si llega en la dirección: /diagnostico/?area=Corporativo
(function(){var a=new URLSearchParams(location.search).get('area'),s=document.getElementById('d-area');
if(a&&s){for(var i=0;i<s.options.length;i++)if(s.options[i].text===a)s.selectedIndex=i;}})();
