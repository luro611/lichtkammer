// Update: Der nächste Schritt wird von selbst abgeschickt (jeder Schritt ist eine eigene kurze Anfrage).
// Ohne dieses Skript funktioniert alles mit einem Klick je Schritt. Stoppt bei Fehlern und Hinweisen (data-auto="0").
(function () {
  var form = document.getElementById('upd-next');
  if (!form || form.getAttribute('data-auto') !== '1') { return; }
  var text = document.getElementById('upd-text');
  var btn = document.getElementById('upd-go');
  var secs = 1;
  if (text) { text.textContent = 'Der nächste Schritt startet gleich von selbst …'; }
  window.setTimeout(function () {
    if (btn) { btn.disabled = true; }
    if (text) { text.textContent = 'Bitte warten, der Schritt läuft. Das Fenster bitte nicht schließen.'; }
    form.submit();
  }, secs * 1000);
})();
