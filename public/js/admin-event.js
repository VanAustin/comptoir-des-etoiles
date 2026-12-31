// Fiche d'un événement : « Service à table » n'est proposé qu'avec « Avec cuisine ».
// Le serveur applique la même règle ; sans JavaScript, le choix reste affiché, sans effet sans cuisine.

const kitchen = document.getElementById("with-kitchen");
const tableField = document.querySelector("[data-needs-kitchen]");

if (kitchen && tableField) {
  // La case garde son état : « Avec cuisine » décochée par erreur, puis recochée, rien n'est à refaire
  const sync = () => {
    tableField.hidden = !kitchen.checked;
  };
  kitchen.addEventListener("change", sync);
  sync();
}
