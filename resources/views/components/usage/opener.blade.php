{{-- Opens "Credit usage" (components/usage/breakdown) from any link to it, or from the page's address.
     The box is looked for when it is asked for: with a member's first voice it comes after the page has opened. --}}
<script>
  (function () {
    var ID = 'usage-breakdown';
    function open() {
      var box = document.getElementById(ID);
      if (!box) return;
      if (box.hidden) { box.hidden = false; box.classList.add('is-opening'); }
      box.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
    }
    document.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('a[href="#' + ID + '"]');
      if (!a) return;
      e.preventDefault();
      open();
      if (history.replaceState) history.replaceState(null, '', '#' + ID);
    });
    if (location.hash === '#' + ID) open();
  })();
</script>
