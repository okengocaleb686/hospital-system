document.addEventListener("DOMContentLoaded", () => {
  const messageHref = document.body.dataset.userRole === "nurse"
    ? "nurse-messages.php"
    : (document.body.dataset.userRole === "staff"
      ? "staff-messages.php"
      : "messages.php");
  document.querySelectorAll(".sidebar").forEach((sidebar) => {
    const navigation = sidebar.querySelector("nav .nav-list, nav ul");
    if (!navigation) return;

    const existingLink = [...navigation.querySelectorAll("a")].find((link) => {
      const label = link.querySelector(".nav-label") || link;
      return label.textContent.trim() === "Messages";
    });

    if (existingLink) {
      existingLink.href = messageHref;
      if (document.body.dataset.userRole !== "nurse") {
        existingLink.querySelector(".nav-count")?.remove();
      }
      return;
    }

    const listItem = document.createElement("li");
    const link = document.createElement("a");
    link.className = "nav-link";
    link.href = messageHref;
    link.innerHTML = '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span>';
    listItem.append(link);
    navigation.append(listItem);
  });
});