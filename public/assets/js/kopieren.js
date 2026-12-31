// Kopierknopf: data-copy="<id des Feldes>". Ohne Skript lässt sich der Wert von Hand markieren.
document.querySelectorAll('[data-copy]').forEach(function (b) {
  b.addEventListener('click', function () {
    var i = document.getElementById(b.getAttribute('data-copy'));
    i.select();
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(i.value).then(function () { b.textContent = 'Kopiert'; });
    }
  });
});
