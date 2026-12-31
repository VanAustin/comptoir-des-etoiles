// Menu « Profil » de l'administration : le navigateur l'ouvre et le ferme (details).
// Ici, on le referme aussi en touchant ailleurs ou avec Échap.

const menu = document.querySelector("[data-profile]");

if (menu) {
  document.addEventListener("click", (event) => {
    if (!menu.contains(event.target)) {
      menu.open = false;
    }
  });
  menu.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && menu.open) {
      menu.open = false;
      menu.querySelector("summary").focus();
    }
  });
}
