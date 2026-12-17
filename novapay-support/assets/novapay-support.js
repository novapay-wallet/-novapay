(function () {
  "use strict";

  const config = window.NovaPaySupportConfig;
  if (!config || !config.apiUrl || !config.mode) return;

  const words = config.strings || {};
  const customerSessionKey = "novapaySupportTicket";

  function readTicket() {
    try {
      const ticketPrefix = "#nps-ticket=";
      if (window.location.hash.startsWith(ticketPrefix)) {
        const encoded = window.location.hash.slice(ticketPrefix.length).split("&")[0];
        const match = decodeURIComponent(encoded).match(/^(\d+)\.([a-f0-9]{64})$/);
        window.history.replaceState(
          window.history.state,
          "",
          window.location.pathname + window.location.search
        );
        if (match) {
          const emailedTicket = { id: Number(match[1]), token: match[2] };
          saveTicket(emailedTicket);
          return emailedTicket;
        }
      }

      const saved = sessionStorage.getItem(customerSessionKey);
      if (!saved) return null;
      const parsed = JSON.parse(saved);
      return parsed && parsed.id && /^[a-f0-9]{64}$/.test(parsed.token) ? parsed : null;
    } catch (error) {
      return null;
    }
  }

  function saveTicket(ticket) {
    try {
      sessionStorage.setItem(customerSessionKey, JSON.stringify(ticket));
    } catch (error) {
      return false;
    }
    return true;
  }

  function forgetTicket() {
    try {
      sessionStorage.removeItem(customerSessionKey);
    } catch (error) {
      // The current page can still be used when browser storage is disabled.
    }
  }

  function element(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function button(text, className, label) {
    const node = element("button", className, text);
    node.type = "button";
    if (label) node.setAttribute("aria-label", label);
    return node;
  }

  function formatDate(value) {
    if (!value) return "";
    const date = new Date(value.replace(" ", "T") + "Z");
    if (Number.isNaN(date.getTime())) return "";
    return new Intl.DateTimeFormat("pt-BR", {
      dateStyle: "short",
      timeStyle: "short"
    }).format(date);
  }

  async function request(path, options) {
    const settings = options || {};
    const headers = { Accept: "application/json" };
    if (settings.body) headers["Content-Type"] = "application/json";
    if (config.mode === "admin" && config.restNonce) {
      headers["X-WP-Nonce"] = config.restNonce;
    }

    let response;
    try {
      response = await fetch(config.apiUrl + path, {
        method: settings.method || "GET",
        credentials: "same-origin",
        headers: headers,
        body: settings.body ? JSON.stringify(settings.body) : undefined
      });
    } catch (error) {
      throw new Error(words.networkError || "Não foi possível conectar.");
    }

    let result;
    try {
      result = await response.json();
    } catch (error) {
      throw new Error(words.networkError || "Não foi possível conectar.");
    }
    if (!response.ok) {
      throw new Error(result && result.message ? result.message : words.networkError);
    }
    return result;
  }

  function alertBox(className, message) {
    const node = element("div", "nps-alert " + className, message);
    node.setAttribute("role", "status");
    return node;
  }

  function createCustomerApp(root) {
    let ticket = readTicket();
    let refreshTimer = null;
    let submitting = false;
    let loadingCustomerThread = false;

    function stopRefresh() {
      if (refreshTimer) window.clearInterval(refreshTimer);
      refreshTimer = null;
    }

    function showForm(message) {
      stopRefresh();
      ticket = null;
      forgetTicket();
      root.replaceChildren();

      const card = element("section", "nps-customer-card");
      const intro = element("div", "nps-customer-intro");
      intro.append(
        element("span", "nps-eyebrow", "NOVAPAY · ATENDIMENTO"),
        element("h2", "", "Como podemos ajudar?"),
        element("p", "", "Envie sua mensagem e nossa equipe responderá por aqui.")
      );
      card.append(intro);
      if (message) card.append(alertBox("nps-alert-error", message));

      const form = element("form", "nps-form");
      const name = inputField(words.name || "Seu nome", "name", "text", true);
      const email = inputField(words.email || "E-mail", "email", "email", true);
      const subject = inputField(words.subject || "Assunto", "subject", "text", true);
      const messageField = element("label", "nps-field");
      messageField.append(element("span", "", words.message || "Como podemos ajudar?"));
      const textarea = document.createElement("textarea");
      textarea.name = "message";
      textarea.rows = 5;
      textarea.required = true;
      textarea.maxLength = 5000;
      textarea.autocomplete = "off";
      messageField.append(textarea);

      const honeypot = inputField(words.website || "Deixe este campo vazio.", "website", "text", false);
      honeypot.classList.add("nps-honeypot");
      honeypot.setAttribute("aria-hidden", "true");
      const send = element("button", "nps-primary", words.newConversation || "Iniciar atendimento");
      send.type = "submit";
      form.append(name, email, subject, messageField, honeypot, send);
      form.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (submitting) return;
        submitting = true;
        send.disabled = true;
        send.textContent = words.loading || "Carregando…";
        const data = Object.fromEntries(new FormData(form).entries());
        try {
          const created = await request("conversations", { method: "POST", body: data });
          ticket = { id: created.id, token: created.token };
          const storageBlocked = !saveTicket(ticket);
          submitting = false;
          renderThread(true);
          if (storageBlocked || !created.email_sent) {
            const status = root.querySelector(".nps-thread-status");
            if (status) {
              const notices = [];
              if (!created.email_sent) notices.push("Não foi possível enviar o link de acesso por e-mail.");
              if (storageBlocked) notices.push("Mantenha esta aba aberta para continuar esta conversa.");
              status.before(alertBox("nps-alert-info", notices.join(" ")));
            }
          }
        } catch (error) {
          submitting = false;
          send.disabled = false;
          send.textContent = words.newConversation || "Iniciar atendimento";
          const currentError = card.querySelector(".nps-alert-error");
          if (currentError) currentError.remove();
          card.insertBefore(alertBox("nps-alert-error", error.message), form);
        }
      });
      card.append(form);

      const privacy = element(
        "p",
        "nps-privacy-note",
        "O acesso a esta conversa fica salvo nesta sessão do navegador. Não compartilhe este dispositivo."
      );
      card.append(privacy);
      root.append(card);
    }

    function inputField(label, name, type, required) {
      const field = element("label", "nps-field");
      field.append(element("span", "", label));
      const input = document.createElement("input");
      input.type = type;
      input.name = name;
      input.required = Boolean(required);
      if (name === "email") input.autocomplete = "email";
      else if (name === "name") input.autocomplete = "name";
      else input.autocomplete = "off";
      field.append(input);
      return field;
    }

    function renderThread(initial, failure) {
      if (!ticket) return showForm(failure);
      stopRefresh();
      root.replaceChildren();
      const card = element("section", "nps-customer-card nps-thread-card");
      const header = element("div", "nps-customer-thread-header");
      const intro = element("div");
      intro.append(
        element("span", "nps-eyebrow", "NOVAPAY · ATENDIMENTO"),
        element("h2", "", "Sua conversa")
      );
      const newTicket = button("Novo atendimento", "nps-link-button");
      newTicket.addEventListener("click", function () { showForm(); });
      header.append(intro, newTicket);
      card.append(header);

      const status = element("div", "nps-thread-status", words.loadingThread || "Carregando conversa…");
      status.setAttribute("aria-live", "polite");
      card.append(status);
      const messages = element("div", "nps-messages");
      messages.setAttribute("aria-live", "polite");
      messages.setAttribute("aria-label", "Histórico da conversa");
      card.append(messages);

      const form = element("form", "nps-reply-form");
      const textarea = document.createElement("textarea");
      textarea.name = "message";
      textarea.rows = 3;
      textarea.maxLength = 5000;
      textarea.required = true;
      textarea.placeholder = words.message || "Escreva sua mensagem…";
      const send = element("button", "nps-primary nps-reply-button", words.sendMessage || "Enviar mensagem");
      send.type = "submit";
      form.append(textarea, send);
      card.append(form);
      root.append(card);

      form.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (submitting || !textarea.value.trim()) return;
        submitting = true;
        send.disabled = true;
        try {
          await request("customer/reply", {
            method: "POST",
            body: { id: ticket.id, token: ticket.token, message: textarea.value }
          });
          textarea.value = "";
          await loadThread();
        } catch (error) {
          status.textContent = error.message;
          status.classList.add("nps-status-error");
          if (/inválido ou expirado/i.test(error.message)) showForm(error.message);
        } finally {
          submitting = false;
          send.disabled = false;
        }
      });

      async function loadThread() {
        if (loadingCustomerThread || !ticket) return;
        loadingCustomerThread = true;
        try {
          const thread = await request("customer/thread", {
            method: "POST",
            body: { id: ticket.id, token: ticket.token }
          });
          status.className = "nps-thread-status";
          const statusLabel = thread.status === "resolved"
            ? (words.statusResolved || "Resolvida")
            : thread.status === "pending"
              ? (words.statusPending || "Pendente")
              : (words.statusOpen || "Aberta");
          status.textContent = (thread.subject || "") + " · " + statusLabel;
          form.hidden = false;
          const wasNearBottom = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 80;
          messages.replaceChildren();
          thread.messages.forEach(function (item) {
            messages.append(messageBubble(item, item.role === "admin" ? "support" : "customer"));
          });
          if (initial || wasNearBottom) messages.scrollTop = messages.scrollHeight;
          initial = false;
        } catch (error) {
          status.textContent = error.message;
          status.classList.add("nps-status-error");
          if (/inválido ou expirado/i.test(error.message)) {
            stopRefresh();
            forgetTicket();
            ticket = null;
            form.hidden = true;
          }
        } finally {
          loadingCustomerThread = false;
        }
      }

      loadThread();
      refreshTimer = window.setInterval(loadThread, 15000);
    }

    renderThread(true);
  }

  function messageBubble(message, kind) {
    const article = element("article", "nps-message nps-message-" + kind);
    const heading = element("div", "nps-message-heading");
    heading.append(
      element("strong", "", message.name || (kind === "support" ? words.agent : words.customer)),
      element("time", "", formatDate(message.createdAt))
    );
    article.append(heading, element("p", "nps-message-body", message.body || ""));
    return article;
  }

  function createAdminApp(root) {
    root.replaceChildren();
    const header = element("div", "nps-admin-heading");
    const title = element("div");
    title.append(
      element("h1", "", words.adminTitle || "Atendimento NovaPay"),
      element("p", "", words.adminSubtitle || "")
    );
    const notificationButton = button(words.enableNotifications || "Ativar notificações", "nps-notification-button");
    notificationButton.addEventListener("click", async function () {
      if (!("Notification" in window)) {
        showToast("Este navegador não oferece notificações.");
        return;
      }
      try {
        const permission = await Notification.requestPermission();
        if (permission === "granted") {
          notificationButton.textContent = "Notificações ativadas";
          notificationButton.disabled = true;
        } else {
          showToast(words.notificationDenied || "As notificações estão bloqueadas.");
        }
      } catch (error) {
        showToast(words.notificationDenied || "As notificações não puderam ser ativadas.");
      }
    });
    header.append(title, notificationButton);

    const layout = element("div", "nps-inbox");
    const sidebar = element("aside", "nps-inbox-sidebar");
    const filters = element("div", "nps-inbox-filters");
    const list = element("div", "nps-conversation-list");
    const thread = element("section", "nps-inbox-thread");
    const toast = element("div", "nps-toast");
    toast.setAttribute("role", "status");
    toast.hidden = true;
    root.append(header, layout, toast);
    layout.append(sidebar, thread);
    sidebar.append(filters, list);

    let currentFilter = "open";
    let currentPage = 1;
    let hasMoreConversations = false;
    let selectedId = null;
    let conversations = [];
    let seenMessages = new Map();
    const readStorageKey = "novapaySupportRead:" + (config.adminUserId || "admin");
    let readMessages = loadReadMessages();
    let initialized = false;
    let suppressNotificationsOnce = false;
    let loadingList = false;
    let listRefreshPending = false;
    let listAppendPending = false;
    let loadingThread = false;
    let displayedMessageId = 0;

    const filterOptions = [
      ["open", words.openTickets || "Abertas"],
      ["pending", words.pending || "Pendentes"],
      ["resolved", words.resolved || "Resolvidas"],
      ["all", words.allTickets || "Todas"],
    ];
    filterOptions.forEach(function (option) {
      const filterButton = button(option[1], "nps-filter-button");
      filterButton.dataset.filter = option[0];
      filterButton.addEventListener("click", function () {
        currentFilter = option[0];
        selectedId = null;
        currentPage = 1;
        hasMoreConversations = false;
        conversations = [];
        seenMessages = new Map();
        displayedMessageId = 0;
        list.scrollTop = 0;
        suppressNotificationsOnce = true;
        renderFilters();
        list.replaceChildren(element("p", "nps-empty-list", words.loading || "Carregando…"));
        loadConversations(false);
      });
      filters.append(filterButton);
    });
    renderFilters();

    function renderFilters() {
      filters.querySelectorAll(".nps-filter-button").forEach(function (node) {
        node.classList.toggle("is-active", node.dataset.filter === currentFilter);
        node.setAttribute("aria-pressed", node.dataset.filter === currentFilter ? "true" : "false");
      });
    }

    function showToast(message) {
      toast.textContent = message;
      toast.hidden = false;
      window.clearTimeout(showToast.timer);
      showToast.timer = window.setTimeout(function () { toast.hidden = true; }, 5000);
    }

    function loadReadMessages() {
      try {
        const saved = JSON.parse(window.localStorage.getItem(readStorageKey) || "{}");
        return new Map(
          Object.keys(saved).map(function (id) { return [Number(id), Number(saved[id])]; })
        );
      } catch (error) {
        return new Map();
      }
    }

    function markRead(conversationId, messageId) {
      readMessages.set(Number(conversationId), Number(messageId));
      try {
        window.localStorage.setItem(readStorageKey, JSON.stringify(Object.fromEntries(readMessages)));
      } catch (error) {
        // The inbox still works when browser storage is unavailable.
      }
    }

    function isUnread(conversation) {
      return conversation.lastSender === "customer" &&
        Number(conversation.lastMessageId) > (readMessages.get(Number(conversation.id)) || 0);
    }

    window.addEventListener("storage", function (event) {
      if (event.key === readStorageKey) {
        readMessages = loadReadMessages();
        renderList();
      }
    });

    function notifyIncoming(conversation) {
      const titleText = "NovaPay · " + (conversation.name || words.customer);
      const bodyText = conversation.subject + ": " + (conversation.lastMessage || "");
      showToast("Nova mensagem de " + (conversation.name || words.customer) + ".");
      if ("Notification" in window && Notification.permission === "granted" && document.hidden) {
        try {
          new Notification(titleText, { body: bodyText.slice(0, 180) });
        } catch (error) {
          showToast(words.notificationDenied || "As notificações não puderam ser exibidas.");
        }
      }
    }

    async function loadConversations(manual, appendPage) {
      if (loadingList) {
        if (appendPage) listAppendPending = true;
        else listRefreshPending = true;
        return;
      }
      loadingList = true;
      if (manual) showToast(words.loading || "Carregando…");
      try {
        const page = appendPage ? currentPage + 1 : 1;
        const result = await request(
          "admin/conversations?status=" + encodeURIComponent(currentFilter) + "&page=" + page
        );
        const items = result && result.items;
        if (!Array.isArray(items)) throw new Error(words.networkError || "Resposta inválida.");
        if (initialized && !appendPage && !suppressNotificationsOnce) {
          items.forEach(function (item) {
            const previousId = seenMessages.get(item.id);
            if (previousId !== undefined && item.lastMessageId > previousId && item.lastSender === "customer") {
              if (item.id !== selectedId || document.hidden) notifyIncoming(item);
            } else if (previousId === undefined && item.lastSender === "customer") {
              const isNewTicket = !conversations.some(function (oldItem) { return oldItem.id === item.id; });
              if (isNewTicket && (item.id !== selectedId || document.hidden)) notifyIncoming(item);
            }
          });
        }
        if (appendPage) {
          const knownIds = new Set(conversations.map(function (item) { return item.id; }));
          conversations = conversations.concat(items.filter(function (item) { return !knownIds.has(item.id); }));
          currentPage = result.page;
          hasMoreConversations = Boolean(result.hasMore);
        } else {
          const freshIds = new Set(items.map(function (item) { return item.id; }));
          const olderItems = currentPage > 1
            ? conversations.filter(function (item) { return !freshIds.has(item.id); })
            : [];
          conversations = items.concat(olderItems);
          if (currentPage === 1) hasMoreConversations = Boolean(result.hasMore);
        }
        seenMessages = new Map(conversations.map(function (item) { return [item.id, item.lastMessageId]; }));
        suppressNotificationsOnce = false;
        renderList();
        if (selectedId && conversations.some(function (item) { return item.id === selectedId; })) {
          const selected = conversations.find(function (item) { return item.id === selectedId; });
          if (!loadingThread) loadThread(selectedId, false);
        } else if (!selectedId) {
          showWelcome();
        } else {
          selectedId = null;
          showWelcome();
        }
        initialized = true;
      } catch (error) {
        showToast(error.message);
        if (!initialized) {
          list.replaceChildren(alertBox("nps-alert-error", error.message));
        }
      } finally {
        loadingList = false;
        if (listAppendPending) {
          listAppendPending = false;
          loadConversations(false, true);
        }
        if (listRefreshPending) {
          listRefreshPending = false;
          loadConversations(false);
        }
      }
    }

    function renderList() {
      const scrollTop = list.scrollTop;
      list.replaceChildren();
      if (!conversations.length) {
        list.append(element("p", "nps-empty-list", words.noConversations || "Nenhuma conversa por aqui."));
      } else {
        conversations.forEach(function (conversation) {
          const item = button("", "nps-conversation-item");
          item.classList.toggle("is-selected", conversation.id === selectedId);
          item.setAttribute("aria-pressed", conversation.id === selectedId ? "true" : "false");
          const top = element("div", "nps-conversation-top");
          const name = element("strong", "nps-conversation-name", conversation.name);
          if (isUnread(conversation)) {
            name.append(element("span", "nps-unread-indicator", "Nova"));
          }
          top.append(name, element("time", "", formatDate(conversation.updatedAt)));
          item.append(top);
          item.append(element("div", "nps-conversation-subject", conversation.subject));
          item.append(element("div", "nps-conversation-preview", conversation.lastMessage || ""));
          if (conversation.lastSender === "customer") item.classList.add("has-customer-reply");
          item.addEventListener("click", function () {
            selectedId = conversation.id;
            displayedMessageId = 0;
            renderList();
            loadThread(conversation.id, true);
          });
          list.append(item);
        });
      }
      if (hasMoreConversations) {
        const loadMore = button(words.loadMore || "Carregar mais conversas", "nps-load-more");
        loadMore.addEventListener("click", function () { loadConversations(false, true); });
        list.append(loadMore);
      }
      list.scrollTop = scrollTop;
    }

    function showWelcome() {
      thread.replaceChildren();
      const welcome = element("div", "nps-thread-welcome");
      welcome.append(
        element("span", "nps-welcome-icon", "✳"),
        element("h2", "", words.chooseConversation || "Selecione uma conversa para ver o histórico.")
      );
      thread.append(welcome);
    }

    async function loadThread(id, showLoading) {
      if (loadingThread) return;
      loadingThread = true;
      if (showLoading) {
        thread.replaceChildren(element("div", "nps-thread-loading", words.loadingThread || "Carregando conversa…"));
      }
      try {
        const messages = await request("admin/conversations/" + id + "/messages");
        if (selectedId !== id) return;
        const conversation = conversations.find(function (item) { return item.id === id; });
        if (!conversation) return;
        displayedMessageId = messages.length ? Number(messages[messages.length - 1].id) : 0;
        markRead(id, displayedMessageId);
        renderList();
        const shouldStickToBottom = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 90;
        renderThread(conversation, messages);
        if (showLoading || shouldStickToBottom) thread.scrollTop = thread.scrollHeight;
      } catch (error) {
        showToast(error.message);
        if (showLoading) thread.replaceChildren(alertBox("nps-alert-error", error.message));
      } finally {
        loadingThread = false;
      }
    }

    function renderThread(conversation, messages) {
      thread.replaceChildren();
      const panel = element("div", "nps-selected-thread");
      const panelHeader = element("div", "nps-selected-header");
      const customer = element("div", "nps-selected-customer");
      customer.append(
        element("h2", "", conversation.name),
        element("a", "nps-customer-email", conversation.email)
      );
      customer.querySelector("a").href = "mailto:" + encodeURIComponent(conversation.email);
      customer.querySelector("a").textContent = conversation.email;
      const statusSelect = document.createElement("select");
      statusSelect.className = "nps-status-select";
      statusSelect.setAttribute("aria-label", words.conversationStatus || "Status do atendimento");
      [
        ["open", words.statusOpen || "Aberta"],
        ["pending", words.statusPending || "Pendente"],
        ["resolved", words.statusResolved || "Resolvida"]
      ].forEach(function (option) {
        const node = element("option", "", option[1]);
        node.value = option[0];
        node.selected = conversation.status === option[0];
        statusSelect.append(node);
      });
      statusSelect.addEventListener("change", async function () {
        statusSelect.disabled = true;
        try {
          await request("admin/conversations/" + conversation.id + "/status", {
            method: "POST",
            body: { status: statusSelect.value }
          });
          await loadConversations(false);
        } catch (error) {
          showToast(error.message);
          statusSelect.disabled = false;
          statusSelect.value = conversation.status;
        }
      });
      panelHeader.append(customer, statusSelect);
      panel.append(panelHeader, element("div", "nps-selected-subject", conversation.subject));
      const history = element("div", "nps-admin-messages");
      history.setAttribute("aria-label", "Histórico da conversa");
      messages.forEach(function (message) {
        history.append(messageBubble(message, message.role === "admin" ? "support" : "customer"));
      });
      panel.append(history);

      const composer = element("form", "nps-admin-composer");
      const textarea = document.createElement("textarea");
      textarea.name = "message";
      textarea.rows = 2;
      textarea.maxLength = 5000;
      textarea.required = true;
      textarea.placeholder = words.adminReply || "Escreva sua resposta…";
      const send = element("button", "nps-primary", words.reply || "Responder");
      send.type = "submit";
      composer.append(textarea, send);
      composer.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (!textarea.value.trim()) return;
        send.disabled = true;
        try {
          await request("admin/conversations/" + conversation.id + "/reply", {
            method: "POST",
            body: { message: textarea.value }
          });
          textarea.value = "";
          await loadConversations(false);
        } catch (error) {
          showToast(error.message);
          send.disabled = false;
        }
      });
      panel.append(composer);
      thread.append(panel);
    }

    loadConversations(true);
    window.setInterval(function () { loadConversations(false); }, 15000);
  }

  document.querySelectorAll("[data-nps-app]").forEach(function (root) {
    const mode = root.dataset.npsApp || config.mode;
    if (mode === "customer") createCustomerApp(root);
    if (mode === "admin") createAdminApp(root);
  });
})();
