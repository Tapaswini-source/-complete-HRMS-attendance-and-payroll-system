/**
 * Forest Luxe HRMS Client-Side Enhancements
 */

document.addEventListener('DOMContentLoaded', () => {
  const sidebar = document.getElementById('luxeSidebar');
  const backdrop = document.getElementById('luxeSidebarBackdrop');
  const toggleBtn = document.getElementById('sidebarToggleBtn');

  const closeSidebar = () => {
    if (sidebar) sidebar.classList.remove('open');
    if (backdrop) backdrop.classList.remove('show');
  };

  if (toggleBtn && sidebar) {
    toggleBtn.addEventListener('click', () => {
      sidebar.classList.toggle('open');
      if (backdrop) backdrop.classList.toggle('show');
    });
  }

  if (backdrop) {
    backdrop.addEventListener('click', closeSidebar);
  }

  const clockEl = document.getElementById('luxeLiveClock');
  if (clockEl) {
    const tz = clockEl.dataset.timezone || undefined;
    const updateClock = () => {
      try {
        const now = new Date();
        clockEl.textContent = now.toLocaleTimeString([], {
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
          timeZone: tz
        });
      } catch (e) {
        clockEl.textContent = new Date().toLocaleTimeString();
      }
    };
    updateClock();
    setInterval(updateClock, 1000);
  }

  const markReadBtn = document.getElementById('markNotificationsReadBtn');
  if (markReadBtn) {
    markReadBtn.addEventListener('click', async (ev) => {
      ev.preventDefault();
      const endpoint = markReadBtn.dataset.endpoint;
      const csrf = markReadBtn.dataset.csrf;
      if (!endpoint) return;
      try {
        const resp = await fetch(endpoint, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf || ''
          },
          body: JSON.stringify({ action: 'mark_all_read' })
        });
        if (resp.ok) {
          const badge = document.getElementById('notifBadgeCount');
          if (badge) badge.remove();
          document.querySelectorAll('.notif-unread-item').forEach((el) => {
            el.classList.remove('fw-semibold', 'notif-unread-item');
            el.style.backgroundColor = '';
          });
        }
      } catch (err) {
        console.error('Notification update failed', err);
      }
    });
  }

  document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (ev) => {
      const msg = form.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
      if (!window.confirm(msg)) {
        ev.preventDefault();
      }
    });
  });

  document.querySelectorAll('input[data-table-filter]').forEach((input) => {
    const targetId = input.getAttribute('data-table-filter');
    const table = document.getElementById(targetId);
    if (!table) return;
    input.addEventListener('input', () => {
      const q = input.value.trim().toLowerCase();
      table.querySelectorAll('tbody tr').forEach((tr) => {
        const text = tr.textContent.toLowerCase();
        tr.style.display = text.includes(q) ? '' : 'none';
      });
    });
  });
});

window.FOREST_LUXE_PALETTE = {
  deepBlack: '#0B0F0D',
  darkForest: '#1F2A1F',
  forestGreen: '#3E5A3F',
  sageGreen: '#8CA98C',
  champagne: '#D9C7A3',
  mutedGold: '#B08D57',
  warmWhite: '#F5F4EF'
};
