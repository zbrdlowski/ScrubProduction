console.log("ORDER DETAIL ACTIONS LOADED v-profile-1");

function showOrderActionToast(type, message, title) {
  message = message || "Action failed";
  title = title || "";

  if (window.toastr && typeof window.toastr[type] === "function") {
    window.toastr.options = Object.assign(
      {
        closeButton: true,
        progressBar: true,
        positionClass: "toast-top-right",
        timeOut: 5500,
      },
      window.toastr.options || {},
    );
    window.toastr[type](message, title);
    return;
  }

  let container = document.querySelector(".order-action-toast-container");
  if (!container) {
    container = document.createElement("div");
    container.className = "order-action-toast-container";
    container.style.position = "fixed";
    container.style.top = "16px";
    container.style.right = "16px";
    container.style.zIndex = "1080";
    container.style.maxWidth = "360px";
    document.body.appendChild(container);
  }

  const toast = document.createElement("div");
  const bootstrapType = type === "error" ? "danger" : type;
  toast.className =
    "alert alert-" + bootstrapType + " shadow mb-2 order-action-toast";
  toast.style.borderRadius = "6px";
  toast.style.cursor = "pointer";
  toast.innerHTML =
    (title ? "<strong>" + escapeOrderActionHtml(title) + "</strong><br>" : "") +
    escapeOrderActionHtml(message);
  toast.addEventListener("click", function () {
    toast.remove();
  });
  container.appendChild(toast);
  setTimeout(function () {
    toast.remove();
  }, 6000);
}

function escapeOrderActionHtml(value) {
  return String(value ?? "").replace(/[&<>"']/g, function (m) {
    return {
      "&": "&amp;",
      "<": "&lt;",
      ">": "&gt;",
      '"': "&quot;",
      "'": "&#039;",
    }[m];
  });
}

function parseOrderActionError(xhr) {
  if (xhr && xhr.responseJSON) return xhr.responseJSON;
  if (xhr && xhr.responseText) {
    try {
      return JSON.parse(xhr.responseText);
    } catch (e) {
      return null;
    }
  }
  return null;
}

function orderActionMessage(resp, fallback) {
  return resp && (resp.error || resp.message)
    ? resp.error || resp.message
    : fallback;
}

function updateOrderAssignmentCells(resp) {
  if (!resp || !resp.order_id) return;

  if (resp.avatars_html !== undefined) {
    $('[data-assigned-cell="' + resp.order_id + '"]').html(resp.avatars_html);
  }

  if (resp.take_assign_html !== undefined) {
    $('[data-take-assign-cell="' + resp.order_id + '"]').html(
      resp.take_assign_html,
    );
  }
}

function refreshVisibleOrderDetail(orderId) {
  orderId = parseInt(orderId, 10) || 0;
  if (!orderId || typeof window.refreshOrderDetail !== "function") return;

  const $ordersDetail = $("#detail-" + orderId);
  const $profileDetailRow = $(
    '.profile-order-detail-row[data-detail-for="' + orderId + '"]',
  );

  if (
    ($ordersDetail.length &&
      ($ordersDetail.is(":visible") || $ordersDetail.data("loaded"))) ||
    ($profileDetailRow.length && $profileDetailRow.is(":visible"))
  ) {
    window.refreshOrderDetail(orderId);
  }
}

function updateOrderQuickItemCount(orderId, count) {
  const $trigger = $('.js-quick-item-status[data-order-id="' + Number(orderId) + '"]');
  $trigger.prop("hidden", count === 0).find("[data-quick-item-count]").text(count);
  $trigger.siblings("[data-quick-item-empty]").prop("hidden", count !== 0);
}

function refreshDetailAfterQuickItemEdit(orderId) {
  const $detail = $("#detail-" + orderId);
  if ($detail.is(":visible")) {
    window.refreshOrderDetail(orderId, null, { preserveVisibility: true });
  } else {
    $detail.removeData("loaded");
  }
}

function handleOrderActionFailure($btn, resp, fallback, fallbackOrderId) {
  const orderId = (resp && resp.order_id) || fallbackOrderId || 0;
  const isConflict = !!(resp && resp.conflict_code);

  showOrderActionToast(
    isConflict ? "warning" : "error",
    orderActionMessage(resp, fallback),
    isConflict ? "Obsadené" : "Chyba",
  );
  updateOrderAssignmentCells(resp);

  if (typeof window.refreshProfileOrdersList === "function" && orderId) {
    window.refreshProfileOrdersList(orderId);
  } else {
    refreshVisibleOrderDetail(orderId);
  }

  if ($btn && $btn.length) {
    const originalText = $btn.data("original-text") || $btn.text() || "TAKE";
    $btn.prop("disabled", false).text(originalText);
  }
}

$(document)
  .off("click.takeOrder", ".btn-take-order")
  .on("click.takeOrder", ".btn-take-order", function (e) {
    e.preventDefault();
    e.stopPropagation();

    const $btn = $(this);
    const orderId = $btn.data("order-id");
    const deptCode = $btn.data("dept-code") || "";
    const itemId = parseInt($btn.data("item-id"), 10) || 0;

    if (!orderId) {
      showOrderActionToast("error", "Missing order ID", "Chyba");
      return;
    }

    $btn.data("original-text", $btn.text());
    $btn.prop("disabled", true).text("...");

    $.ajax({
      url: "scripts/orders/take_order.php",
      method: "POST",
      dataType: "json",
      data: {
        order_id: orderId,
        dept_code: deptCode,
        item_id: itemId,
      },
      success: function (resp) {
        if (!resp || !resp.ok) {
          handleOrderActionFailure(
            $btn,
            resp,
            itemId > 0
              ? "Položku sa nepodarilo prevziať."
              : "Objednávku sa nepodarilo prevziať.",
            orderId,
          );
          return;
        }

        // V profile contexte refreshujeme zoznam + znova otvoríme detail
        if (typeof window.refreshProfileOrdersList === "function") {
          window.refreshProfileOrdersList(orderId);
          return;
        }

        if (resp.avatars_html !== undefined && resp.order_id) {
          $('[data-assigned-cell="' + resp.order_id + '"]').html(resp.avatars_html);

          if (resp.take_assign_html !== undefined) {
            $('[data-take-assign-cell="' + resp.order_id + '"]').html(resp.take_assign_html);
          } else {
            // Fallback, keby take_assign_html z nejakého dôvodu chýbal.
            $btn.remove();
          }

          if (itemId > 0) {
            if (typeof window.refreshOrderDetail === "function") {
              window.refreshOrderDetail(resp.order_id);
            } else {
              location.reload();
            }
          }
          return;
        }

        location.reload();
      },
      error: function (xhr) {
        console.log(xhr.responseText);
        handleOrderActionFailure(
          $btn,
          parseOrderActionError(xhr),
          itemId > 0
            ? "Položku sa nepodarilo prevziať."
            : "Objednávku sa nepodarilo prevziať.",
          orderId,
        );
      },
    });
  });
(function () {
  let currentOptionsItemId = 0;
  let currentInternalOptions = {};
  let currentCustomerOptions = {};
  let currentCanEditOptions = false;

  function copyTextFallback(text) {
    const textarea = document.createElement("textarea");
    textarea.value = text;
    textarea.style.position = "fixed";
    textarea.style.left = "-9999px";
    document.body.appendChild(textarea);
    textarea.focus();
    textarea.select();

    let copied = false;
    try {
      copied = document.execCommand("copy");
    } catch (e) {
      copied = false;
    }

    document.body.removeChild(textarea);
    return copied;
  }

  function escapeHtml(str) {
    return String(str ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  function getOptionsData($btn) {
    const raw = $btn.attr("data-options") || "{}";

    try {
      return JSON.parse(raw);
    } catch (e) {
      return {};
    }
  }

  window.getOptionsData = getOptionsData;

  function getRawOptionsData($btn) {
    const raw =
      $btn.attr("data-options-raw") || $btn.attr("data-options") || "{}";

    try {
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === "object" && !Array.isArray(parsed)
        ? parsed
        : {};
    } catch (e) {
      return {};
    }
  }

  function getOptionLabelMap($btn) {
    const raw = $btn.attr("data-option-labels") || "{}";

    try {
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === "object" && !Array.isArray(parsed)
        ? parsed
        : {};
    } catch (e) {
      return {};
    }
  }

  function humanizeOptionKey(key) {
    const normalized = String(key || "")
      .trim()
      .replace(/_/g, "-")
      .toLowerCase();

    const overrides = {
      "base-material": "Material",
      "graphics-finish": "Finish",
      grip: "Grip",
      "tr-swingarms": "Tr. Swingarms",
      printer: "Printer",
      name: "Rider Name",
      number: "Rider Number",
      "patch-style": "Patch Style",
      "waterproof-seams": "Waterproof Seams",
      "enduro-pocket": "Enduro Pocket",
      "side-brand-patches": "Side Brand Patches",
      "my-item-note": "My Item Note",
      "buyer-note": "Buyer Note",
      "category-info": "Category Info",
    };

    if (overrides[normalized]) {
      return overrides[normalized];
    }

    return String(key || "")
      .replace(/[_-]+/g, " ")
      .replace(/\s+/g, " ")
      .trim()
      .replace(/\b\w/g, function (chr) {
        return chr.toUpperCase();
      });
  }

  function stripProtectedOptions(data) {
    const copy = { ...(data || {}) };

    if (!window.isSuperAdmin) {
      delete copy._item;
      delete copy._source_raw;
    }

    return copy;
  }

  function isEbaySourceCode(sourceCode) {
    return String(sourceCode || "").toUpperCase().includes("EBAY");
  }

  function shouldKeepEbayOption(key) {
    const normalized = String(key || "")
      .trim()
      .replace(/_/g, "-")
      .toLowerCase();

    if (!normalized || normalized === "reason") {
      return false;
    }

    const exactKeep = new Set([
      "buyer-note",
      "my-item-note",
      "note",
      "name",
      "number",
      "name-font",
      "number-font",
      "name-color",
      "number-color",
      "base-material",
      "graphics-finish",
      "grip",
      "tr-swingarms",
      "printer",
      "uploaded-file",
      "upload",
      "file",
      "logo",
      "item-title",
      "custom-label",
      "category-info",
      "patch-style",
      "waterproof-seams",
      "enduro-pocket",
      "side-brand-patches",
      "fitting",
      "applyinggraphics",
    ]);
    if (exactKeep.has(normalized)) {
      return true;
    }

    const partialKeep = [
      "bike",
      "manufacturer",
      "material",
      "finish",
      "graphics",
      "rim",
      "fork",
      "file",
      "logo",
      "upload",
      "font",
      "number",
      "name",
      "buyer-note",
      "my-item-note",
    ];

    return partialKeep.some(function (fragment) {
      return normalized.includes(fragment);
    });
  }

  function renderManualReasonBlock(reason) {
    const text = String(reason || "").trim();
    if (!text) {
      return "";
    }

    return `
      <div class="alert alert-info border-info mb-3">
        <div class="font-weight-bold mb-1">Manual item reason</div>
        <div style="white-space:pre-wrap;">${escapeHtml(text)}</div>
      </div>
    `;
  }

  function renderOptionsPretty(data, labelMap = {}, meta = {}) {
    const sourceCode = String(meta.sourceCode || "");
    const isEbay = isEbaySourceCode(sourceCode);
    const manualReason = String(meta.manualReason || "").trim();
    if (!data || Object.keys(data).length === 0) {
      const reasonBlock = renderManualReasonBlock(manualReason);
      return reasonBlock || '<div class="text-muted">No options</div>';
    }

    const isPatchDetail = Object.prototype.hasOwnProperty.call(
      data,
      "patch-style",
    );

    function section(title, obj) {
      if (!obj || Object.keys(obj).length === 0) return "";

      let rows = "";

      for (let k in obj) {
        rows += `
          <div class="mb-1">
            <span class="text-muted">${escapeHtml(k)}:</span>
            <b style="white-space:pre-wrap;">${escapeHtml(obj[k])}</b>
          </div>
        `;
      }

      return `
        <div class="card bg-secondary mb-3">
          <div class="card-header py-2">
            <b>${escapeHtml(title)}</b>
          </div>
          <div class="card-body py-2">
            ${rows}
          </div>
        </div>
      `;
    }

    const bike = {};
    const personal = {};
    const graphics = {};
    const files = {};
    const other = {};

    for (let k in data) {
      // technické raw import dáta iba pre superadmina
      if (!window.isSuperAdmin && (k === "_item" || k === "_source_raw")) {
        continue;
      }
      let v = data[k];
      const key = k.toLowerCase();

      if (v === null || v === "") continue;
      if (String(k).startsWith("_")) continue;
      if (typeof v === "object") continue;
      if (key === "reason") continue;
      if (isEbay && !shouldKeepEbayOption(k)) continue;

      let label = labelMap[k] || humanizeOptionKey(k);

      if (k === "name-color") label = "Number Plates Color";
      if (k === "applyinggraphics") label = "Fitting";

      if (k === "number-font" || k === "name-font") {
        const match = String(v).match(/(\d+)$/);
        if (match) v = match[1];
      }

      if (
        k === "Category Info" ||
        key.includes("category") ||
        key.includes("bike") ||
        key.includes("manufacturer")
      ) {
        bike[label] = v;
      } else if (
        key.includes("name") ||
        key.includes("number") ||
        key.includes("font")
      ) {
        personal[label] = v;
      } else if (
        key.includes("material") ||
        key.includes("finish") ||
        key.includes("graphics") ||
        key.includes("rim") ||
        key.includes("fork")
      ) {
        graphics[label] = v;
      } else if (
        key.includes("file") ||
        key.includes("logo") ||
        key.includes("upload")
      ) {
        files[label] = v;
      } else {
        other[label] = v;
      }
    }

    let warnings = [];

    if (!meta.descriptionJob && !isPatchDetail && !data.name && !data.Name)
      warnings.push("Missing rider name");
    if (!meta.descriptionJob && !isPatchDetail && !data.file && !data.logo && !data.uploaded_file)
      warnings.push("Missing uploaded file / logo");

    let html = "";
    html += renderManualReasonBlock(manualReason);

    if (warnings.length) {
      html += `
        <div class="alert alert-warning">
          <b>Check before production:</b><br>
          ${warnings.map((w) => `<span class="badge badge-danger mr-1">${escapeHtml(w)}</span>`).join("")}
        </div>
      `;
    }

    html += section("Bike / Category", bike);
    html += section("Personalization", personal);
    html += section("Graphics", graphics);
    html += section("Files", files);
    html += section("Other", other);

    return html;
  }

  window.renderOptionsPretty = renderOptionsPretty;

  function optionEditorType(value) {
    if (typeof value === "number") return "number";
    if (typeof value === "boolean") return "boolean";
    if (value !== null && typeof value === "object") return "json";
    return "text";
  }

  function optionEditorValue(value, type) {
    if (type === "json") {
      return JSON.stringify(value, null, 2);
    }
    if (value === null || typeof value === "undefined") {
      return "";
    }
    return String(value);
  }

  function optionTypeOptions(selected) {
    return ["text", "number", "boolean", "json"]
      .map(function (type) {
        return (
          '<option value="' +
          type +
          '"' +
          (type === selected ? " selected" : "") +
          ">" +
          type +
          "</option>"
        );
      })
      .join("");
  }

  function optionGroupForKey(key) {
    const normalized = String(key || "").toLowerCase();

    if (
      key === "Category Info" ||
      normalized.includes("category") ||
      normalized.includes("bike") ||
      normalized.includes("manufacturer")
    ) {
      return "Bike / Category";
    }

    if (
      normalized.includes("name") ||
      normalized.includes("number") ||
      normalized.includes("font")
    ) {
      return "Personalization";
    }

    if (
      normalized.includes("material") ||
      normalized.includes("finish") ||
      normalized.includes("graphics") ||
      normalized.includes("rim") ||
      normalized.includes("fork")
    ) {
      return "Graphics";
    }

    if (
      normalized.includes("file") ||
      normalized.includes("logo") ||
      normalized.includes("upload")
    ) {
      return "Files";
    }

    return "Other";
  }

  function optionEditorRow(key, value) {
    const type = key === "" ? "text" : optionEditorType(value);

    return `
      <div class="customer-option-row py-2 border-bottom border-secondary">
        <div class="form-row align-items-start">
          <div class="col-md-4 mb-2 mb-md-0">
            <input type="text"
                   class="form-control form-control-sm customer-option-key"
                   value="${escapeHtml(key)}"
                   placeholder="Field">
          </div>
          <div class="col-md-2 mb-2 mb-md-0">
            <select class="form-control form-control-sm customer-option-type">
              ${optionTypeOptions(type)}
            </select>
          </div>
          <div class="col-md-5 mb-2 mb-md-0">
            <textarea class="form-control form-control-sm customer-option-value"
                      rows="${type === "json" ? 4 : 1}"
                      placeholder="Value">${escapeHtml(optionEditorValue(value, type))}</textarea>
          </div>
          <div class="col-md-1 text-right">
            <button type="button" class="btn btn-xs btn-outline-danger btn-remove-customer-option">×</button>
          </div>
        </div>
      </div>
    `;
  }

  function renderCustomerOptionsEditor(data) {
    const keys = Object.keys(data || {});
    if (!keys.length) {
      keys.push("");
    }

    const groups = {
      "Bike / Category": [],
      Personalization: [],
      Graphics: [],
      Files: [],
      Other: [],
    };

    keys.forEach(function (key) {
      const value = key === "" ? "" : data[key];
      const groupName = key === "" ? "Other" : optionGroupForKey(key);
      groups[groupName].push(optionEditorRow(key, value));
    });

    let html = "";
    Object.keys(groups).forEach(function (groupName) {
      if (!groups[groupName].length) return;

      html += `
        <div class="card bg-secondary mb-3 customer-option-group" data-option-group="${escapeHtml(groupName)}">
          <div class="card-header py-2">
            <b>${escapeHtml(groupName)}</b>
          </div>
          <div class="card-body py-0 customer-option-group-body">
            ${groups[groupName].join("")}
          </div>
        </div>
      `;
    });

    $("#customerOptionsEditor").html(html);
  }

  function collectCustomerOptionsEditorData() {
    const data = {};

    $("#customerOptionsEditor .customer-option-row").each(function () {
      const $row = $(this);
      const key = $row.find(".customer-option-key").val().trim();
      if (!key) return;

      const type = $row.find(".customer-option-type").val();
      const rawValue = $row.find(".customer-option-value").val();

      if (type === "number") {
        const value = Number(rawValue);
        if (!Number.isFinite(value)) {
          throw new Error('Invalid number for "' + key + '"');
        }
        data[key] = value;
      } else if (type === "boolean") {
        data[key] = /^(1|true|yes|y|ano)$/i.test(String(rawValue).trim());
      } else if (type === "json") {
        data[key] = rawValue.trim() === "" ? null : JSON.parse(rawValue);
      } else {
        data[key] = rawValue;
      }
    });

    return data;
  }

  function renderInternalOptions(data) {
    const visibleKeys = Object.keys(data || {}).filter(function (key) {
      return !String(key).startsWith("_");
    });

    if (!data || visibleKeys.length === 0) {
      return '<div class="text-muted">No internal production blocks yet.</div>';
    }

    let html = "";

    visibleKeys.forEach(function (blockName) {
      html += `
        <div class="card bg-secondary mb-2">
          <div class="card-header py-2">
            <b>${escapeHtml(blockName)}</b>
          </div>
          <div class="card-body py-2">
      `;

      const fields = data[blockName] || {};

      Object.keys(fields).forEach(function (key) {
        html += `
          <div class="mb-1">
            <span class="text-muted">${escapeHtml(key)}:</span>
            <b>${escapeHtml(fields[key])}</b>
          </div>
        `;
      });

      html += `
          </div>
        </div>
      `;
    });

    return html;
  }
  window.renderInternalOptions = renderInternalOptions;

  function renderInternalEditor(data) {
    let html = "";
    const visibleData = {};

    Object.keys(data || {}).forEach(function (blockName) {
      if (String(blockName).startsWith("_")) return;
      visibleData[blockName] = data[blockName];
    });

    if (Object.keys(visibleData).length === 0) {
      Object.assign(visibleData, {
        "Production Info": {
          Note: "",
        },
      });
    }

    Object.keys(visibleData).forEach(function (blockName) {
      const fields = visibleData[blockName] || {};

      html += `
        <div class="card bg-secondary mb-2 internal-block">
          <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <input type="text"
                   class="form-control form-control-sm internal-block-name"
                   value="${escapeHtml(blockName)}"
                   placeholder="Block name"
                   style="max-width:320px;">

            <div>
              <button type="button" class="btn btn-xs btn-outline-light btn-add-internal-field">
                <i class="fas fa-plus"></i> Field
              </button>
              <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-block">
                <i class="fas fa-trash"></i>
              </button>
            </div>
          </div>

          <div class="card-body py-2 internal-fields">
      `;

      Object.keys(fields).forEach(function (key) {
        html += `
          <div class="form-row align-items-center mb-2 internal-field">
            <div class="col-md-4">
              <input type="text" class="form-control form-control-sm internal-field-key" value="${escapeHtml(key)}" placeholder="Field name">
            </div>
            <div class="col-md-7">
              <input type="text" class="form-control form-control-sm internal-field-value" value="${escapeHtml(fields[key])}" placeholder="Value">
            </div>
            <div class="col-md-1 text-right">
              <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-field">×</button>
            </div>
          </div>
        `;
      });

      html += `
          </div>
        </div>
      `;
    });

    $("#internalBlocksEditor").html(html);
  }
  window.renderInternalEditor = renderInternalEditor;
  function collectInternalEditorData() {
    const data = {};

    $("#internalBlocksEditor .internal-block").each(function () {
      const blockName = $(this).find(".internal-block-name").val().trim();

      if (!blockName) return;

      data[blockName] = {};

      $(this)
        .find(".internal-field")
        .each(function () {
          const key = $(this).find(".internal-field-key").val().trim();
          const value = $(this).find(".internal-field-value").val().trim();

          if (key) data[blockName][key] = value;
        });

      if (Object.keys(data[blockName]).length === 0) {
        delete data[blockName];
      }
    });

    return data;
  }
  window.collectInternalEditorData = collectInternalEditorData;

  function findOpenOrderIdFromElement($el) {
    // profile_orders.php detail row
    const $profileDetailRow = $el.closest(
      "tr.profile-order-detail-row, .profile-order-detail-row",
    );
    if ($profileDetailRow.length) {
      return parseInt($profileDetailRow.data("detail-for"), 10) || 0;
    }

    // orders.php detail wrapper/row
    const $detailWrap = $el.closest(".detail-wrap");
    if ($detailWrap.length) {
      const $detailRow = $detailWrap.closest("tr");
      const $ordersRow = $detailRow.prev(".order-row");

      if ($ordersRow.length) {
        return parseInt($ordersRow.data("order-id"), 10) || 0;
      }
    }

    // fallback: button/select has order id directly
    const directOrderId = $el.data("order-id");
    if (directOrderId) {
      return parseInt(directOrderId, 10) || 0;
    }

    return 0;
  }

  function refreshOrderDetail(orderId, onLoaded, { preserveVisibility = false } = {}) {
    orderId = parseInt(orderId, 10) || 0;

    if (!orderId) {
      location.reload();
      return;
    }

    $.post(
      "scripts/orders/get_order_detail.php",
      {
        order_id: orderId,
      },
      function (res) {
        if (!res || !res.ok) {
          if (preserveVisibility) $("#detail-" + orderId).removeData("loaded");
          else location.reload();
          return;
        }

        // orders.php layout
        const $ordersDetail = $("#detail-" + orderId);
        if ($ordersDetail.length) {
          $ordersDetail.html(res.html);
          if (!preserveVisibility) $ordersDetail.show();
          if (typeof onLoaded === "function") onLoaded($ordersDetail);
          return;
        }

        // profile_orders.php layout — vždy znova hľadáme element v aktuálnom DOM
        // (nie cez closure premenné, ktoré môžu ukazovať na detached elementy)
        const $profileDetailRow = $(
          '.profile-order-detail-row[data-detail-for="' + orderId + '"]',
        );
        if ($profileDetailRow.length) {
          $profileDetailRow.show();
          // Hľadáme bunku priamo v aktuálnom DOM — nie zo starej premennej
          $profileDetailRow.find("td").first().html(res.html);
          if (typeof onLoaded === "function") onLoaded($profileDetailRow);
          return;
        }

        location.reload();
      },
      "json",
    ).fail(function () {
      if (preserveVisibility) $("#detail-" + orderId).removeData("loaded");
      else location.reload();
    });
  }
  window.refreshOrderDetail = refreshOrderDetail;

  $(document)
    .off("click.orderProductUrl", ".btn-set-product-url, .btn-edit-product-url")
    .on("click.orderProductUrl", ".btn-set-product-url, .btn-edit-product-url", function (e) {
      e.preventDefault();
      e.stopPropagation();

      var $btn = $(this);
      var itemId = $btn.data("item-id");
      var orderId = parseInt($btn.data("order-id"), 10) || findOpenOrderIdFromElement($btn);
      var currentUrl = String($btn.data("current-url") || "");
      var url = prompt("Paste product URL. Leave empty to use the auto-generated SKU link.", currentUrl);

      if (url === null) return;

      $.ajax({
        url: "scripts/orders/update_item_product_url.php",
        method: "POST",
        dataType: "json",
        data: {
          item_id: itemId,
          product_url: url,
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Product URL save failed");
            return;
          }

          var resolvedOrderId = orderId || parseInt(resp.order_id, 10) || 0;
          if (resolvedOrderId) {
            if (typeof window.reloadOrderDetail === "function") {
              window.reloadOrderDetail(resolvedOrderId);
            } else {
              refreshOrderDetail(resolvedOrderId);
            }
            return;
          }

          location.reload();
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          var message =
            (xhr.responseJSON && xhr.responseJSON.error) ||
            (xhr.responseJSON && xhr.responseJSON.message) ||
            "Product URL request failed";
          alert(message);
        },
      });
    });

  function findInlineActionRow($el, primarySelector) {
    return $el.closest(primarySelector + ", .form-row");
  }

  function triggerEnterSave($field) {
    function clickButton($btn, allowHidden) {
      $btn = $btn
        .filter(function () {
          return allowHidden || $(this).is(":visible");
        })
        .filter(":not(:disabled)")
        .first();
      if (!$btn.length) return false;

      $btn.trigger("click");
      return true;
    }

    if (
      $field.is(
        ".order-priority-select, .order-status-select, .order-types-select, .item-status-select",
      )
    ) {
      $field.trigger("change");
      return true;
    }

    const $headerEdit = $field.closest(".order-header-edit");
    if ($headerEdit.length) {
      return clickButton($headerEdit.find(".btn-save-order-header"), true);
    }

    const $invoiceRow = findInlineActionRow($field, ".invoice-add-row");
    if ($invoiceRow.find(".btn-add-invoice").length) {
      return clickButton($invoiceRow.find(".btn-add-invoice"));
    }

    const $trackingRow = findInlineActionRow($field, ".tracking-add-row");
    if ($trackingRow.find(".btn-add-tracking").length) {
      return clickButton($trackingRow.find(".btn-add-tracking"));
    }

    const $noteEditor = $field.closest(".production-note-editor");
    if ($noteEditor.length) {
      return clickButton($noteEditor.find(".btn-save-production-note"));
    }

    const $manualItemBox = $field.closest(".manual-item-box");
    if ($manualItemBox.length) {
      return clickButton($manualItemBox.find(".btn-add-manual-item"));
    }

    const $itemRow = $field.closest("tr");
    if ($itemRow.length) {
      if ($field.is(".item-waiting-note, .item-expected-date")) {
        if (clickButton($itemRow.find(".btn-save-waiting"), true)) {
          return true;
        }

        const $statusSelect = $itemRow.find(".item-status-select").first();
        if ($statusSelect.length && !$statusSelect.prop("disabled")) {
          $statusSelect.trigger("change");
          return true;
        }
      }

      if (clickButton($itemRow.find(".btn-save-item"))) {
        return true;
      }
    }

    if ($field.closest("#customerOptionsEditBox").length) {
      return clickButton($("#btnSaveCustomerOptions"));
    }

    if ($field.closest("#internalOptionsEditBox").length) {
      return clickButton($("#btnSaveInternalOptions"));
    }

    const $financialCard = $field.closest("[data-order-financial-card]");
    if ($financialCard.length) {
      return clickButton($financialCard.find(".btn-save-financial-total"), true);
    }

    const $scope = $field.closest(
      ".form-row, .card, .modal-content, .detail-wrap, .profile-order-detail-row",
    );
    return clickButton(
      $scope.find(
        '.btn-save, .btn-add, [class*="btn-save-"], [class*="btn-add-"]',
      ),
    );
  }

  $(document)
    .off("click.saveWaiting", ".btn-save-waiting")
    .on("click.saveWaiting", ".btn-save-waiting", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const $row = $btn.closest("tr");
      const itemId =
        parseInt($btn.data("item-id"), 10) ||
        parseInt($row.find(".item-waiting-note").data("item-id"), 10) ||
        parseInt($row.find(".item-expected-date").data("item-id"), 10) ||
        0;
      const orderId = findOpenOrderIdFromElement($btn);

      if (!itemId) {
        alert("Missing item ID");
        return;
      }

      const $noteInput = $('.item-waiting-note[data-item-id="' + itemId + '"]')
        .filter(":visible")
        .last();

      const $dateInput = $('.item-expected-date[data-item-id="' + itemId + '"]')
        .filter(":visible")
        .last();

      const note = $noteInput.val() || "";
      const expectedDate = $dateInput.val() || "";

      $btn.prop("disabled", true);

      $.ajax({
        url: "scripts/orders/update_item_waiting.php",
        method: "POST",
        dataType: "json",
        data: {
          item_id: itemId,
          note: note,
          expected_date: expectedDate,
        },
        success: function (resp) {
          if (!resp || (!resp.success && !resp.ok)) {
            alert(
              resp && (resp.message || resp.error)
                ? resp.message || resp.error
                : "Waiting save failed",
            );
            $btn.prop("disabled", false);
            return;
          }

          $row
            .find(".item-waiting-note, .item-expected-date")
            .css("border-color", "#28a745");

          setTimeout(function () {
            $row
              .find(".item-waiting-note, .item-expected-date")
              .css("border-color", "");
          }, 800);

          $btn.prop("disabled", false);

          if (resp.traffic_summary || resp.order_status) {
            applyTrafficSummaryToRow(
              orderId,
              resp.traffic_summary,
              resp.order_status,
              resp.department_statuses,
              resp.department_labels,
              resp.department_colors,
              {
                html: resp.status_html,
                label: resp.order_status_label,
                color: resp.order_status_color,
                statusOverride: resp.status_override,
              },
            );
          }
        },
        error: function (xhr) {
          console.log("WAITING SAVE ERROR", xhr.status, xhr.responseText);
          alert(
            "Waiting save request failed\nHTTP: " +
              xhr.status +
              "\n\n" +
              (xhr.responseText || ""),
          );
          $btn.prop("disabled", false);
        },
      });
    });
  $(document)
    .off("keydown.orderDetailEnterSave")
    .on(
      "keydown.orderDetailEnterSave",
      ".detail-wrap input, .detail-wrap textarea, .detail-wrap select, .profile-order-detail-row input, .profile-order-detail-row textarea, .profile-order-detail-row select, #optionsModal input, #optionsModal textarea, #optionsModal select",
      function (e) {
        if ((e.key && e.key !== "Enter") || (!e.key && e.which !== 13)) return;
        if (e.isComposing || e.shiftKey) return;

        const $field = $(this);
        if ($field.is(":disabled, [readonly]")) return;
        if ($field.is(".item-product-spec-field, [data-product-note-text]")) return;

        if (triggerEnterSave($field)) {
          e.preventDefault();
          e.stopPropagation();
        }
      },
    );

  /**
   * Aplikuje traffic summary + order status button priamo na riadok tabuľky — čisté DOM, žiadny AJAX.
   * Volaná s dátami ktoré už prišli v odpovedi update_item_status.php.
   */
  function applyTrafficSummaryToRow(
    orderId,
    summary,
    orderStatus,
    departmentStatuses,
    departmentLabels,
    departmentColors,
    orderStatusMeta,
  ) {
    orderId = parseInt(orderId, 10) || 0;
    if (!orderId) return;

    const $row = $(
      '.profile-order-row[data-order-id="' +
        orderId +
        '"], ' +
        '.order-row[data-order-id="' +
        orderId +
        '"]',
    );
    if (!$row.length) return;

    // ── 1. SEMAFOR ──────────────────────────────────────────────────
    if (summary) {
      let $trafficCell = $row.find("td.traffic-cell").first();

      if (!$trafficCell.length) {
        $trafficCell = $row
          .find("td")
          .filter(function () {
            return (
              $(this)
                .find(".badge")
                .filter(function () {
                  return /^[GPSF]$/.test($(this).text().trim());
                }).length > 0
            );
          })
          .first();
      }

      if ($trafficCell.length) {
        const colorMap = {
          GREEN: "badge-success",
          ORANGE: "badge-warning",
          RED: "badge-danger",
        };
        let html = "";
        ["G", "F", "P", "S"].forEach(function (type) {
          if (!summary[type]) return;
          const state = String(summary[type]).toUpperCase();
          const cls = colorMap[state] || "badge-secondary";
          const deptStatus =
            departmentStatuses && departmentStatuses[type]
              ? String(departmentStatuses[type]).toUpperCase()
              : "";
          const deptLabel =
            departmentLabels && departmentLabels[type]
              ? String(departmentLabels[type]).trim()
              : "";
          const deptColor =
            departmentColors && departmentColors[type]
              ? String(departmentColors[type]).trim()
              : "";
          let style = "font-size:1rem;padding:.5em .7em;";
          let badgeClass = cls;

          if (deptColor) {
            badgeClass = "";
            style +=
              "background-color:" +
              deptColor +
              ";border-color:" +
              deptColor +
              ";color:#fff;";
          }

          html +=
            '<span class="badge ' +
            badgeClass +
            ' mr-1" style="' +
            style +
            '" title="' +
            type +
            " - " +
            (deptLabel || state) +
            (deptStatus ? " (" + deptStatus + ")" : "") +
            '">' +
            type +
            "</span>";
        });
        $trafficCell.html(html);
      }
    }

    // ── 2. STATUS BUTTON ─────────────────────────────────────────────
    if (orderStatus) {
      const $statusCell = $row.find("td[data-status-cell]").first();
      if ($statusCell.length) {
        const $statusContent = $statusCell.find(".orders-status-content").first();
        const $statusTarget = $statusContent.length ? $statusContent : $statusCell;
        const s = String(orderStatus).toUpperCase();
        const meta = orderStatusMeta || {};
        const statusHtml = String(meta.html || "").trim();
        const statusOverride =
          meta.statusOverride === true ||
          String(meta.statusOverride || "0") === "1";
        const workflowPausedHtml =
          '<span class="badge badge-warning ml-1" title="Item changes are saved, but the overall order status is locked">' +
          '<i class="fas fa-lock mr-1"></i>Workflow paused</span>';

        if (statusHtml) {
          $statusCell
            .attr("data-status-code", s)
            .attr("data-status-color", meta.color || "")
            .attr("data-status-label", meta.label || s.replace(/_/g, " "));
          $statusTarget.html(statusHtml + (statusOverride ? workflowPausedHtml : ""));
          return;
        }

        // Fallback farby — zrkadlo ordersStatusDefinitionFallbacks() v orders_status_helpers.php
        const colorFallbackMap = {
          PENDING:          "#7c3aed",
          NEW:              "#17a2b8",
          IN_PROGRESS:      "#ffc107",
          NEED_INFO:        "#dc3545",
          DRAFT_REQUESTED:  "#17a2b8",
          DRAFT_READY:      "#20c997",
          RIPPED:           "#0d6efd",
          PRINT_QUEUE:      "#0d6efd",
          PRODUCTION:       "#ffc107",
          READY_TO_INVOICE: "#28a745",
          READY_TO_SHIP:    "#28a745",
          DONE:             "#28a745",
          SHIPPED:          "#28a745",
          HOLD:             "#6c757d",
          CANCELLED:        "#6c757d",
          COMMUNICATION:    "#17a2b8",
          COMPLETED:        "#28a745",
          READY:            "#28a745",
          WAITING_PARTS:    "#ffc107",
        };

        // Preferujeme farbu uloženú v data-atribúte td (nastavuje ju PHP pri renderovaní)
        const storedCode = String($statusCell.attr("data-status-code") || "").toUpperCase();
        const storedColor = storedCode === s ? $statusCell.attr("data-status-color") || "" : "";
        const storedLabel = storedCode === s ? $statusCell.attr("data-status-label") || "" : "";
        const color = storedColor || colorFallbackMap[s] || "#6c757d";
        const label = storedLabel || s.replace(/_/g, " ") || "-";

        const textColor = color === "#ffc107" ? "#212529" : "#fff";
        const chipStyle =
          "background-color:" + color + ";border-color:" + color + ";color:" + textColor + ";pointer-events:none;";

        // Aktualizujeme data-atribúty pre prípadné ďalšie volania
        $statusCell
          .attr("data-status-color", color)
          .attr("data-status-label", label)
          .attr("data-status-code", s);

        $statusTarget.html(
          '<button class="btn btn-xs orders-status-chip" style="' + chipStyle + '">' +
            label +
            "</button>",
        );
      }
    }
  }

  function ensureOptionsModal() {
    if ($("#optionsModal").length) {
      return;
    }

    $("body").append(`
      <div class="modal fade" id="optionsModal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg" role="document">
          <div class="modal-content bg-dark text-light">
            <div class="modal-header border-secondary">
              <h5 class="modal-title">
                <i class="fas fa-list-alt mr-1"></i> Product Detail
              </h5>
              <button type="button" class="close text-light" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close">
                <span aria-hidden="true">&times;</span>
              </button>
            </div>

            <div class="modal-body"></div>

            <div class="modal-footer border-secondary">
              <button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal">
                Close
              </button>
            </div>
          </div>
        </div>
      </div>
    `);
  }

  function resetOptionsModalShell() {
    $("#optionsModal .modal-title").html(
      '<i class="fas fa-list-alt mr-1"></i> Product Detail',
    );
    $("#optionsModal .modal-body").html(`
      <div class="mb-3" id="customerOptionsSection">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="text-muted mb-0">
            <i class="fas fa-download mr-1"></i> Customer / Imported Options
          </h6>

          <button type="button" class="btn btn-sm btn-outline-warning" id="btnEditCustomerOptions">
            <i class="fas fa-edit mr-1"></i> Edit options
          </button>
        </div>

        <div id="customerOptionsView"></div>

        <div id="customerOptionsEditBox" style="display:none;">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <small class="text-muted">Changes here rewrite the customer-facing item options.</small>

            <button type="button" class="btn btn-sm btn-outline-info" id="btnAddCustomerOption">
              <i class="fas fa-plus mr-1"></i> Add field
            </button>
          </div>

          <div id="customerOptionsEditor"></div>

          <div class="d-flex justify-content-end mt-2" style="gap:6px;">
            <button type="button" class="btn btn-sm btn-secondary" id="btnCancelCustomerOptions">
              Back
            </button>
            <button type="button" class="btn btn-sm btn-success" id="btnSaveCustomerOptions">
              <i class="fas fa-save mr-1"></i> Save options
            </button>
          </div>
        </div>
      </div>

      <hr class="border-secondary my-3" id="optionsSectionsDivider">

      <div class="mb-2" id="internalOptionsSection">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="text-muted mb-0">
            <i class="fas fa-tools mr-1"></i> Internal Production Blocks
          </h6>

          <button type="button" class="btn btn-sm btn-outline-warning" id="btnEditInternalOptions">
            <i class="fas fa-edit mr-1"></i> Edit internal
          </button>
        </div>

        <div id="internalOptionsView" class="mb-2"></div>

        <div id="internalOptionsEditBox" style="display:none;">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <small class="text-muted">Add production information as blocks and fields.</small>

            <button type="button" class="btn btn-sm btn-outline-info" id="btnAddInternalBlock">
              <i class="fas fa-plus mr-1"></i> Add block
            </button>
          </div>

          <div id="internalBlocksEditor"></div>

          <div class="d-flex justify-content-end mt-2">
            <button type="button" class="btn btn-sm btn-success" id="btnSaveInternalOptions">
              <i class="fas fa-save mr-1"></i> Save internal blocks
            </button>
          </div>
        </div>
      </div>
    `);
  }

  $(document)
    .off("click.orderDetailActions", ".btn-view-options")
    .on("click.orderDetailActions", ".btn-view-options", function (e) {
      e.preventDefault();
      e.stopPropagation();

      ensureOptionsModal();
      resetOptionsModalShell();

      const $btn = $(this);
      const detailTitle = String(
        $btn.attr("data-detail-title") || "Product Detail",
      );
      const data = getOptionsData($btn);
      const productNoteKeys = $btn.data("productNoteOptionKeys");
      if (data && Array.isArray(productNoteKeys)) {
        productNoteKeys.forEach((key) => { delete data[key]; });
      }
      const labelMap = getOptionLabelMap($btn);
      const modalMeta = {
        sourceCode: String($btn.attr("data-source-code") || ""),
        descriptionJob: $btn.attr("data-description-job") === "1",
        manualReason:
          String($btn.attr("data-is-manual-item") || "0") === "1"
            ? String($btn.attr("data-manual-reason") || "")
            : "",
      };
      currentCustomerOptions = stripProtectedOptions(getRawOptionsData($btn));
      currentCanEditOptions =
        String($btn.attr("data-can-edit-options") || "0") === "1";

      $("#optionsModal .modal-title").html(
        '<i class="fas fa-list-alt mr-1"></i> ' + escapeHtml(detailTitle),
      );

      $("#customerOptionsView").html(
        renderOptionsPretty(data, labelMap, modalMeta),
      );
      $("#customerOptionsEditBox").hide();
      $("#btnEditCustomerOptions").toggle(currentCanEditOptions);

      currentOptionsItemId = $btn.data("item-id") || 0;

      try {
        currentInternalOptions = JSON.parse(
          $btn.attr("data-internal-options") || "{}",
        );
      } catch (err) {
        currentInternalOptions = {};
      }

      $("#internalOptionsView").html(
        renderInternalOptions(currentInternalOptions),
      );
      $("#internalOptionsEditBox").hide();
      $("#btnEditInternalOptions").toggle(currentCanEditOptions);

      $("#optionsModal").modal("show");
    });

  $(document)
    .off("click.orderDetailActions", ".btn-copy-options")
    .on("click.orderDetailActions", ".btn-copy-options", async function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const data = getOptionsData($btn);
      const labelMap = getOptionLabelMap($btn);
      let text = "";

      for (let k in data) {
        if (k.startsWith("_")) continue;
        if (typeof data[k] === "object") continue;
        text += `${labelMap[k] || humanizeOptionKey(k)}: ${data[k]}\n`;
      }

      if (!text.trim()) {
        alert("Nothing to copy");
        return;
      }

      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
      } else {
        copyTextFallback(text);
      }

      const oldText = $btn.text();
      $btn.text("COPIED");
      setTimeout(() => $btn.text(oldText), 1000);
    });

  $(document)
    .off("click.orderDetailActions", ".btn-copy-inline")
    .on("click.orderDetailActions", ".btn-copy-inline", async function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const text = $btn.attr("data-copy") || "";

      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
      } else {
        copyTextFallback(text);
      }

      if ($btn.find("i").length || $btn.hasClass("order-header-copy-btn") || $btn.hasClass("order-production-payment-copy")) {
        $btn.addClass("copy-success");
        setTimeout(() => $btn.removeClass("copy-success"), 900);
        return;
      }

      const oldText = $btn.text();
      $btn.text("✔");
      setTimeout(() => $btn.text(oldText), 800);
    });

  $(document)
    .off("click.orderDetailActions", ".btn-assign-item")
    .on("click.orderDetailActions", ".btn-assign-item", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const itemId = $btn.data("item-id");

      $.ajax({
        url: "scripts/orders/assign_order_item.php",
        method: "POST",
        dataType: "json",
        data: { item_id: itemId },
        success: function (resp) {
          if (!resp || !resp.ok) {
            handleOrderActionFailure(
              $btn,
              resp,
              "Položku sa nepodarilo priradiť.",
              findOpenOrderIdFromElement($btn),
            );
            return;
          }

          refreshOrderDetail(findOpenOrderIdFromElement($btn));
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          handleOrderActionFailure(
            $btn,
            parseOrderActionError(xhr),
            "Položku sa nepodarilo priradiť.",
            findOpenOrderIdFromElement($btn),
          );
        },
      });
    });
  $(document)
    .off("click.removeAssignment", ".btn-remove-assignment")
    .on("click.removeAssignment", ".btn-remove-assignment", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const assignmentId = parseInt($btn.data("assignment-id"), 10) || 0;
      const assignmentKind = $btn.data("assignment-kind") || "order";
      const itemId = parseInt($btn.data("item-id"), 10) || 0;
      const orderAssignmentId = parseInt($btn.data("order-assignment-id"), 10) || 0;

      if (!assignmentId && !(assignmentKind === "item" && itemId > 0 && orderAssignmentId > 0)) {
        alert("Missing assignment ID");
        return;
      }

      if (!confirm("Remove this assignment?")) {
        return;
      }

      $btn.prop("disabled", true);

      $.ajax({
        url:
          assignmentKind === "item"
            ? "scripts/orders/remove_order_item_assignment.php"
            : "scripts/orders/remove_order_assignment.php",
        method: "POST",
        dataType: "json",
        data: {
          assignment_id: assignmentId,
          item_id: itemId,
          order_assignment_id: orderAssignmentId,
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Remove assignment failed");
            $btn.prop("disabled", false);
            return;
          }

          if (resp.avatars_html !== undefined && resp.order_id) {
            $('[data-assigned-cell="' + resp.order_id + '"]').html(resp.avatars_html);
          }

          if (resp.take_assign_html !== undefined && resp.order_id) {
            $('[data-take-assign-cell="' + resp.order_id + '"]').html(resp.take_assign_html);
          }

          const orderId = findOpenOrderIdFromElement($btn);

          if (orderId) {
            refreshOrderDetail(orderId);
            return;
          }

          if (resp.avatars_html !== undefined && resp.order_id) {
            return;
          }

          location.reload();
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Remove assignment request failed");
          $btn.prop("disabled", false);
        },
      });
    });

  $(document)
    .off("click.quickItemStatus", ".js-quick-item-status")
    .on("click.quickItemStatus", ".js-quick-item-status", function (e) {
      e.stopPropagation();
      const $trigger = $(this);
      const orderId = Number($trigger.data("order-id"));
      const $modal = $("#quickItemStatusModal");
      const $list = $modal.find("[data-quick-item-status-list]");
      const request = {};
      $modal.data({ orderId, request });
      $modal.find(".modal-title").text("Item status · #" + $trigger.attr("data-order-number"));
      $list.text("Loading items…");
      $modal.off("hidden.bs.modal.quickItemStatus").on("hidden.bs.modal.quickItemStatus", function () {
        if ($trigger.is(":visible")) $trigger.trigger("focus");
      });
      $modal.modal("show");

      $.getJSON("scripts/orders/get_quick_item_status.php", { order_id: orderId })
        .done(function (resp) {
          if ($modal.data("request") !== request) return;
          if (!resp || !resp.ok) {
            $list.text(resp?.error || "Unable to load item statuses.");
            return;
          }
          $list.html(resp.html);
          updateOrderQuickItemCount(orderId, resp.count);
        })
        .fail(function (xhr) {
          if ($modal.data("request") === request) {
            $list.text(xhr.responseJSON?.error || "Unable to load item statuses.");
          }
        });
    });

  function applyItemStatusChangeToRow(resp) {
    if (!resp.order_id) return;

    applyTrafficSummaryToRow(
      resp.order_id,
      resp.traffic_summary,
      resp.order_status,
      resp.department_statuses,
      resp.department_labels,
      resp.department_colors,
      {
        html: resp.status_html,
        label: resp.order_status_label,
        color: resp.order_status_color,
        statusOverride: resp.status_override,
      },
    );

    if (resp.avatars_html !== undefined) {
      $('[data-assigned-cell="' + resp.order_id + '"]').html(resp.avatars_html);
    }

    if (resp.take_assign_html !== undefined) {
      const $cell = $('[data-take-assign-cell="' + resp.order_id + '"]');
      const renderedDepartment = String($cell.data("dept-code") || "").toUpperCase();
      const responseDepartment = String(resp.dept_code || "").toUpperCase();
      if (!renderedDepartment || renderedDepartment === responseDepartment) {
        $cell.html(resp.take_assign_html);
      }
    }
  }

  $(document)
    .off("change.orderDetailActions", ".item-status-select")
    .on("change.orderDetailActions", ".item-status-select", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $select = $(this);

      // Preskočiť skrytý duplikát select (v td so display:none)
      if ($select.closest("td").css("display") === "none") return;

      const itemId = parseInt($select.data("item-id"), 10) || 0;
      const status = $select.val();
      const previousStatus = $select.find("option").filter(function () {
        return this.defaultSelected;
      }).val() || "";
      const $quickItem = $select.closest("[data-quick-status-item]");
      const $quickModal = $quickItem.closest("#quickItemStatusModal");
      const isQuickEdit = $quickModal.length > 0;
      const $scope = isQuickEdit ? $quickItem : $select.closest("tr");
      const itemType = String($scope.attr("data-item-type") || "").trim().toUpperCase();
      const orderId = isQuickEdit ? Number($quickModal.data("orderId")) : findOpenOrderIdFromElement($select);
      const $result = $quickItem.find("[data-quick-status-result]");
      const offerTransfer = itemType === "G" && status === "RTP_READY" && previousStatus !== "RTP_READY";

      if (!itemId) {
        alert("Missing item ID");
        return;
      }

      if (isQuickEdit && (status === previousStatus || $select.prop("disabled"))) return;
      const data = { item_id: itemId, status };
      if (isQuickEdit) {
        data.quick_order_id = orderId;
        data.csrf_token = $quickModal.attr("data-csrf-token");
        $result.removeClass("text-success text-danger").text("Saving…");
      } else {
        data.note = $scope.find(".item-waiting-note").val() ||
          $('.item-waiting-note[data-item-id="' + itemId + '"]').val() || "";
        data.expected_date = $scope.find(".item-expected-date").val() ||
          $('.item-expected-date[data-item-id="' + itemId + '"]').val() || "";
      }
      $select.prop("disabled", true);

      function showFailure(message) {
        $select.prop("disabled", false);
        if (isQuickEdit) {
          $select.val(previousStatus);
          $result.addClass("text-danger").text(message);
        } else {
          alert(message);
        }
      }

      $.ajax({
        url: "scripts/orders/update_item_status.php",
        method: "POST",
        dataType: "json",
        data,
        success: function (resp) {
          if (!resp || (!resp.success && !resp.ok)) {
            showFailure(resp?.message || resp?.error || "Status update failed.");
            return;
          }

          const resolvedOrderId = parseInt(resp.order_id, 10) || orderId;
          applyItemStatusChangeToRow(resp);

          if (isQuickEdit) {
            $select.find("option").each(function () {
              this.defaultSelected = this.value === status;
            });
            $select.val(status).prop("disabled", false);
            $result.addClass("text-success").text("Saved");

            refreshDetailAfterQuickItemEdit(resolvedOrderId);

            const $transfer = $quickItem.find("[data-quick-status-transfer]");
            const button = $transfer.find(".btn-transfer-graphics").get(0);
            if (button) {
              $transfer.prop("hidden", status !== "RTP_READY" && !button.classList.contains("btn-success"));
              if (offerTransfer && !button.disabled && $quickItem.is(":visible")) {
                showGraphicsTransferPrompt(button);
              }
            }
            return;
          }

          // Reload saved fields before offering the same transfer action as the row button.
          refreshOrderDetail(resolvedOrderId, function ($detail) {
            if (!offerTransfer) return;
            const button = $detail.find('.btn-transfer-graphics[data-item-id="' + itemId + '"]').get(0);
            if (button && !button.disabled) showGraphicsTransferPrompt(button);
          });
        },
        error: function (xhr) {
          showFailure(xhr.responseJSON?.message || "Status update request failed.");
        },
      });
    });

  $(document)
    .off("click.orderDetailActionsTracking", ".btn-add-tracking")
    .on("click.orderDetailActionsTracking", ".btn-add-tracking", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const orderId = parseInt($btn.data("order-id"), 10) || 0;
      const $row = findInlineActionRow($btn, ".tracking-add-row");
      const trackingNumber = $.trim(
        String($row.find(".tracking-number").val() || ""),
      );
      const carrier = $.trim(String($row.find(".tracking-carrier").val() || ""));

      if (!orderId || trackingNumber === "") {
        alert("Missing tracking number");
        return;
      }

      $btn.prop("disabled", true);

      $.ajax({
        url: "scripts/orders/add_tracking.php",
        method: "POST",
        dataType: "json",
        data: {
          order_id: orderId,
          tracking_number: trackingNumber,
          carrier: carrier,
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Tracking save failed");
            $btn.prop("disabled", false);
            return;
          }

          $row.find(".tracking-number").val("");
          $row.find(".tracking-carrier").val("");
          refreshOrderDetail(orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Tracking save request failed");
          $btn.prop("disabled", false);
        },
      });
    });

  $(document)
    .off("click.orderDetailActionsTrackingDelete", ".btn-delete-tracking")
    .on(
      "click.orderDetailActionsTrackingDelete",
      ".btn-delete-tracking",
      function (e) {
        e.preventDefault();
        e.stopPropagation();

        const $btn = $(this);
        const id = parseInt($btn.data("id"), 10) || 0;
        const orderId = parseInt($btn.data("order-id"), 10) || 0;

        if (!id) {
          alert("Missing tracking ID");
          return;
        }

        if (!confirm("Delete tracking?")) {
          return;
        }

        $btn.prop("disabled", true);

        $.ajax({
          url: "scripts/orders/delete_tracking.php",
          method: "POST",
          dataType: "json",
          data: { id: id },
          success: function (resp) {
            if (!resp || !resp.ok) {
              alert(resp && resp.error ? resp.error : "Delete failed");
              $btn.prop("disabled", false);
              return;
            }

            refreshOrderDetail(orderId);
          },
          error: function (xhr) {
            console.log(xhr.responseText);
            alert("Delete tracking request failed");
            $btn.prop("disabled", false);
          },
        });
      },
    );

  $(document)
    .off("click.orderDetailActions", ".btn-edit-production-note")
    .on("click.orderDetailActions", ".btn-edit-production-note", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $box = $(this).closest(".production-note-box");

      $box.find(".production-note-display").hide();
      $box.find(".btn-edit-production-note").hide();
      $box.find(".production-note-editor").show();
      $box.find(".production-note-input").focus();
    });

  function setProductScrubNoteEditing($section, editing) {
    const $text = $section.find("[data-product-note-text]");
    const $edit = $section.find("[data-edit-scrub-note]");
    const note = editing ? ($section.attr("data-scrub-note-value") || "") : $text[0].defaultValue;

    $edit.prop("hidden", editing);
    $section.find("[data-scrub-note-actions]").prop("hidden", !editing);
    $section.find("[data-scrub-note-feedback]").prop("hidden", true);
    $section.find("[data-product-note-label]").text(editing ? "Scrub Note" : "Product Note");
    $text.val(note).prop("readOnly", !editing).attr("placeholder", editing ? "Enter Scrub Note…" : "No product notes.");
    (editing ? $text : $edit).trigger("focus");
  }

  $(document)
    .off(".productScrubNote")
    .on("click.productScrubNote", "[data-edit-scrub-note], [data-cancel-scrub-note]", function () {
      setProductScrubNoteEditing($(this).closest("[data-product-note]"), this.hasAttribute("data-edit-scrub-note"));
    })
    .on("click.productScrubNote", "[data-save-scrub-note]", function () {
      const $section = $(this).closest("[data-product-note]");
      const $text = $section.find("[data-product-note-text]");
      const $buttons = $section.find("[data-scrub-note-actions] button");
      const $feedback = $section.find("[data-scrub-note-feedback]");
      const orderId = $section.data("order-id");

      $text.prop("readOnly", true);
      $buttons.prop("disabled", true);
      $feedback.prop("hidden", false).removeClass("text-danger").text("Saving…");

      function showSaveError(message) {
        $feedback.addClass("text-danger").text(message || "Could not save the Scrub Note.");
        $buttons.prop("disabled", false);
        $text.prop("readOnly", false).trigger("focus");
      }

      $.post("scripts/orders/save_product_scrub_note.php", {
        order_id: orderId,
        csrf_token: $section.attr("data-csrf-token"),
        scrub_note: $text.val(),
      }, function (resp) {
        if (!resp?.ok) {
          showSaveError(resp?.message);
          return;
        }
        refreshOrderDetail(orderId, function ($detail) {
          const $updated = $detail.find("[data-product-note]");
          $updated.find("[data-scrub-note-feedback]").addClass("text-success").text(resp.message).prop("hidden", false);
          $updated.find("[data-edit-scrub-note]").get(0)?.focus({ preventScroll: true });
        });
      }, "json").fail(function (xhr) {
        showSaveError(xhr.responseJSON?.message);
      });
    });

  $(document)
    .off("click.orderDetailActions", ".btn-cancel-production-note")
    .on(
      "click.orderDetailActions",
      ".btn-cancel-production-note",
      function (e) {
        e.preventDefault();
        e.stopPropagation();

        const $box = $(this).closest(".production-note-box");

        $box.find(".production-note-editor").hide();
        $box.find(".production-note-display").show();
        $box.find(".btn-edit-production-note").show();
      },
    );

  $(document)
    .off("click.orderDetailActions", ".btn-save-production-note")
    .on("click.orderDetailActions", ".btn-save-production-note", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const orderId = $btn.data("order-id");
      const $box = $btn.closest(".production-note-box");
      const note = $box.find(".production-note-input").val();

      $btn.prop("disabled", true).text("Saving...");

      $.post(
        "scripts/orders/update_production_note.php",
        {
          order_id: orderId,
          production_note: note,
        },
        function (res) {
          if (!res || !res.ok) {
            alert(res && res.error ? res.error : "Save failed");
            $btn.prop("disabled", false).text("Save");
            return;
          }

          refreshOrderDetail(orderId);
        },
        "json",
      ).fail(function () {
        alert("Save note request failed");
        $btn.prop("disabled", false).text("Save");
      });
    });

  $(document)
    .off("click.orderDetailActions", "#btnEditCustomerOptions")
    .on("click.orderDetailActions", "#btnEditCustomerOptions", function (e) {
      e.preventDefault();
      e.stopPropagation();

      if (!currentCanEditOptions) return;

      renderCustomerOptionsEditor(currentCustomerOptions);
      $("#customerOptionsView").hide();
      $("#customerOptionsEditBox").show();
      $("#btnEditCustomerOptions").hide();
      $("#optionsSectionsDivider, #internalOptionsSection").hide();
    });

  $(document)
    .off("click.orderDetailActions", "#btnCancelCustomerOptions")
    .on("click.orderDetailActions", "#btnCancelCustomerOptions", function (e) {
      e.preventDefault();
      e.stopPropagation();

      $("#customerOptionsEditBox").hide();
      $("#customerOptionsView").show();
      $("#btnEditCustomerOptions").show();
      $("#optionsSectionsDivider, #internalOptionsSection").show();
    });

  $(document)
    .off("click.orderDetailActions", "#btnAddCustomerOption")
    .on("click.orderDetailActions", "#btnAddCustomerOption", function (e) {
      e.preventDefault();
      e.stopPropagation();

      let $otherGroup = $(
        '#customerOptionsEditor .customer-option-group[data-option-group="Other"]',
      );
      if (!$otherGroup.length) {
        $("#customerOptionsEditor").append(`
          <div class="card bg-secondary mb-3 customer-option-group" data-option-group="Other">
            <div class="card-header py-2">
              <b>Other</b>
            </div>
            <div class="card-body py-0 customer-option-group-body"></div>
          </div>
        `);
        $otherGroup = $(
          '#customerOptionsEditor .customer-option-group[data-option-group="Other"]',
        );
      }

      $otherGroup
        .find(".customer-option-group-body")
        .append(optionEditorRow("", ""));
      $(
        "#customerOptionsEditor .customer-option-row:last .customer-option-key",
      ).focus();
    });

  $(document)
    .off("click.orderDetailActions", ".btn-remove-customer-option")
    .on(
      "click.orderDetailActions",
      ".btn-remove-customer-option",
      function (e) {
        e.preventDefault();
        e.stopPropagation();

        $(this).closest(".customer-option-row").remove();
      },
    );

  $(document)
    .off("change.orderDetailActions", ".customer-option-type")
    .on("change.orderDetailActions", ".customer-option-type", function () {
      const rows = $(this).val() === "json" ? 4 : 1;
      $(this)
        .closest(".customer-option-row")
        .find(".customer-option-value")
        .attr("rows", rows);
    });

  $(document)
    .off("click.orderDetailActions", "#btnSaveCustomerOptions")
    .on("click.orderDetailActions", "#btnSaveCustomerOptions", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      let data;

      try {
        data = stripProtectedOptions(collectCustomerOptionsEditorData());
      } catch (err) {
        alert(err && err.message ? err.message : "Invalid options data");
        return;
      }

      $btn.prop("disabled", true).text("Saving...");

      $.post(
        "scripts/orders/update_item_options.php",
        {
          item_id: currentOptionsItemId,
          options_json: JSON.stringify(data),
        },
        function (res) {
          if (!res || (!res.ok && !res.success)) {
            alert(
              res && (res.error || res.message)
                ? res.error || res.message
                : "Save failed",
            );
            $btn.prop("disabled", false).text("Save options");
            return;
          }

          $("#optionsModal").modal("hide");
          refreshOrderDetail(
            findOpenOrderIdFromElement(
              $(
                '.btn-view-options[data-item-id="' +
                  currentOptionsItemId +
                  '"]',
              ),
            ),
          );
        },
        "json",
      ).fail(function (xhr) {
        console.log(xhr.responseText);
        alert("Save options request failed");
        $btn.prop("disabled", false).text("Save options");
      });
    });

  $(document)
    .off("click.orderDetailActions", "#btnEditInternalOptions")
    .on("click.orderDetailActions", "#btnEditInternalOptions", function (e) {
      e.preventDefault();
      e.stopPropagation();

      renderInternalEditor(currentInternalOptions);

      $("#internalOptionsEditBox").show();
      $("#btnEditInternalOptions").hide();
    });

  $(document)
    .off("click.orderDetailActions", "#btnAddInternalBlock")
    .on("click.orderDetailActions", "#btnAddInternalBlock", function (e) {
      e.preventDefault();
      e.stopPropagation();

      $("#internalBlocksEditor").append(`
        <div class="card bg-secondary mb-2 internal-block">
          <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <input type="text" class="form-control form-control-sm internal-block-name" value="" placeholder="Block name" style="max-width:320px;">
            <div>
              <button type="button" class="btn btn-xs btn-outline-light btn-add-internal-field">
                <i class="fas fa-plus"></i> Field
              </button>
              <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-block">
                <i class="fas fa-trash"></i>
              </button>
            </div>
          </div>
          <div class="card-body py-2 internal-fields"></div>
        </div>
      `);
    });

  $(document)
    .off("click.orderDetailActions", ".btn-add-internal-field")
    .on("click.orderDetailActions", ".btn-add-internal-field", function (e) {
      e.preventDefault();
      e.stopPropagation();

      $(this).closest(".internal-block").find(".internal-fields").append(`
        <div class="form-row align-items-center mb-2 internal-field">
          <div class="col-md-4">
            <input type="text" class="form-control form-control-sm internal-field-key" placeholder="Field name">
          </div>
          <div class="col-md-7">
            <input type="text" class="form-control form-control-sm internal-field-value" placeholder="Value">
          </div>
          <div class="col-md-1 text-right">
            <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-field">×</button>
          </div>
        </div>
      `);
    });

  $(document)
    .off("click.orderDetailActions", ".btn-remove-internal-field")
    .on("click.orderDetailActions", ".btn-remove-internal-field", function (e) {
      e.preventDefault();
      e.stopPropagation();

      $(this).closest(".internal-field").remove();
    });

  $(document)
    .off("click.orderDetailActions", ".btn-remove-internal-block")
    .on("click.orderDetailActions", ".btn-remove-internal-block", function (e) {
      e.preventDefault();
      e.stopPropagation();

      if (confirm("Remove this block?")) {
        $(this).closest(".internal-block").remove();
      }
    });

  $(document)
    .off("click.orderDetailActions", "#btnSaveInternalOptions")
    .on("click.orderDetailActions", "#btnSaveInternalOptions", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const data = collectInternalEditorData();

      $.post(
        "scripts/orders/update_item_internal_options.php",
        {
          item_id: currentOptionsItemId,
          internal_options_json: JSON.stringify(data),
        },
        function (res) {
          if (!res || (!res.ok && !res.success)) {
            alert(
              res && (res.error || res.message)
                ? res.error || res.message
                : "Save failed",
            );
            return;
          }

          $("#optionsModal").modal("hide");
          refreshOrderDetail(
            findOpenOrderIdFromElement(
              $(
                '.btn-view-options[data-item-id="' +
                  currentOptionsItemId +
                  '"]',
              ),
            ),
          );
        },
        "json",
      ).fail(function (xhr) {
        console.log(xhr.responseText);
        alert("Save internal options request failed");
      });
    });

  $(document)
    .off("change.orderPriority", ".order-priority-select")
    .on("change.orderPriority", ".order-priority-select", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $select = $(this);
      const orderId = $select.data("order-id");
      const priority = $select.val();

      if (!orderId || priority === "") {
        alert("Missing order ID or priority");
        return;
      }

      $select.prop("disabled", true);

      $.ajax({
        url: "scripts/orders/update_order_priority.php",
        method: "POST",
        dataType: "json",
        data: {
          order_id: orderId,
          priority: priority,
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Priority update failed");
            $select.prop("disabled", false);
            return;
          }

          location.reload();
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Priority update request failed");
          $select.prop("disabled", false);
        },
      });
    });

  function refreshOrderAfterWorkflowChange(orderId) {
    if (typeof window.refreshProfileOrdersList === "function") {
      window.refreshProfileOrdersList(orderId);
      return;
    }

    location.reload();
  }

  function ensurePaymentConfirmationModal() {
    let $modal = $("#paymentConfirmationModal");
    if ($modal.length) return $modal;

    if (!$("#paymentConfirmationModalStyles").length) {
      $("<style>", { id: "paymentConfirmationModalStyles" })
        .text(
          ".payment-confirmation-overlay{position:fixed;inset:0;z-index:2050;display:none;align-items:center;justify-content:center;padding:1rem;background:rgba(0,0,0,.72)}" +
            ".payment-confirmation-overlay.is-open{display:flex}" +
            ".payment-confirmation-dialog{width:100%;max-width:460px;background:#343a40;color:#f8f9fa;border:1px solid #6c757d;border-radius:.35rem;box-shadow:0 1rem 3rem rgba(0,0,0,.5)}" +
            ".payment-confirmation-header,.payment-confirmation-footer{display:flex;align-items:center;padding:1rem;border-color:#6c757d}" +
            ".payment-confirmation-header{justify-content:space-between;border-bottom:1px solid #6c757d}" +
            ".payment-confirmation-footer{justify-content:flex-end;gap:.5rem;border-top:1px solid #6c757d}" +
            ".payment-confirmation-body{padding:1rem}" +
            ".payment-confirmation-close{border:0;background:transparent;color:#fff;font-size:1.6rem;line-height:1;cursor:pointer}" +
            ".payment-confirmation-summary{display:flex;justify-content:space-between;margin-top:.75rem;padding:.65rem .75rem;background:rgba(0,0,0,.2);border-radius:.25rem}" +
            ".payment-confirmation-error{display:none;margin-top:.75rem;color:#ffc107;font-size:.875rem}",
        )
        .appendTo("head");
    }

    $modal = $(
      '<div id="paymentConfirmationModal" class="payment-confirmation-overlay" role="dialog" aria-modal="true" aria-labelledby="paymentConfirmationTitle">' +
        '<div class="payment-confirmation-dialog">' +
        '<div class="payment-confirmation-header"><h5 id="paymentConfirmationTitle" class="mb-0"><i class="fas fa-money-check-alt mr-2"></i>Confirm payment</h5><button type="button" class="payment-confirmation-close" aria-label="Close">&times;</button></div>' +
        '<div class="payment-confirmation-body">' +
        '<input type="hidden" class="payment-confirmation-order-id">' +
        '<div class="form-group"><label class="text-muted small mb-1">Expected order value</label><input type="text" class="form-control form-control-sm bg-dark text-light border-secondary payment-confirmation-expected" readonly></div>' +
        '<div class="form-group mb-0"><label class="small mb-1" for="paymentConfirmationReceived">Amount actually received</label><div class="input-group input-group-sm"><input id="paymentConfirmationReceived" type="number" min="0.01" step="0.01" inputmode="decimal" class="form-control bg-dark text-light border-info payment-confirmation-received" autocomplete="off"><div class="input-group-append"><span class="input-group-text bg-secondary text-light border-secondary payment-confirmation-currency"></span></div></div></div>' +
        '<div class="payment-confirmation-summary"><span>Difference:</span><strong class="payment-confirmation-difference">0.00</strong></div>' +
        '<div class="payment-confirmation-error"></div>' +
        '<small class="text-muted d-block mt-3">Confirmation saves the received amount, sets the production date to now, and starts automatic workflow.</small>' +
        '</div>' +
        '<div class="payment-confirmation-footer"><button type="button" class="btn btn-sm btn-secondary payment-confirmation-cancel">Cancel</button><button type="button" class="btn btn-sm btn-success payment-confirmation-save"><i class="fas fa-check mr-1"></i>Confirm and start workflow</button></div>' +
        '</div></div>',
    ).appendTo("body");

    return $modal;
  }

  function closePaymentConfirmationModal() {
    const $modal = $("#paymentConfirmationModal");
    $modal.removeClass("is-open").attr("aria-hidden", "true");
  }

  function updatePaymentDifference($modal) {
    const expected = Number($modal.data("expected-amount"));
    const received = Number(String($modal.find(".payment-confirmation-received").val()).replace(",", "."));
    const currency = String($modal.data("currency") || "");
    const $difference = $modal.find(".payment-confirmation-difference");

    if (!Number.isFinite(expected) || !Number.isFinite(received)) {
      $difference.text("—").removeClass("text-info text-warning text-muted");
      return;
    }

    const difference = Math.round((received - expected) * 100) / 100;
    const sign = difference > 0 ? "+" : "";
    $difference
      .text(sign + difference.toFixed(2) + (currency ? " " + currency : ""))
      .removeClass("text-info text-warning text-muted")
      .addClass(Math.abs(difference) < 0.005 ? "text-muted" : difference > 0 ? "text-info" : "text-warning");
  }

  $(document)
    .off("click.confirmOrderPayment", ".btn-confirm-order-payment")
    .on("click.confirmOrderPayment", ".btn-confirm-order-payment", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $button = $(this);
      const orderId = $button.data("order-id");
      if (!orderId) return;

      const expectedAmount = Number($button.attr("data-expected-amount"));
      const currency = String($button.attr("data-currency") || "");
      const $modal = ensurePaymentConfirmationModal();
      const amountText = Number.isFinite(expectedAmount) ? expectedAmount.toFixed(2) : "";

      $modal.data("source-button", $button);
      $modal.data("expected-amount", expectedAmount);
      $modal.data("currency", currency);
      $modal.find(".payment-confirmation-order-id").val(orderId);
      $modal.find(".payment-confirmation-expected").val(amountText + (currency ? " " + currency : ""));
      $modal.find(".payment-confirmation-received").val(amountText);
      $modal.find(".payment-confirmation-currency").text(currency);
      $modal.find(".payment-confirmation-error").hide().text("");
      $modal.find(".payment-confirmation-save").prop("disabled", false);
      updatePaymentDifference($modal);
      $modal.addClass("is-open").attr("aria-hidden", "false");
      setTimeout(function () {
        $modal.find(".payment-confirmation-received").trigger("focus").select();
      }, 0);
    });

  $(document)
    .off("input.confirmOrderPayment", ".payment-confirmation-received")
    .on("input.confirmOrderPayment", ".payment-confirmation-received", function () {
      updatePaymentDifference($(this).closest(".payment-confirmation-overlay"));
    })
    .off("click.closeOrderPayment", ".payment-confirmation-close, .payment-confirmation-cancel")
    .on("click.closeOrderPayment", ".payment-confirmation-close, .payment-confirmation-cancel", function () {
      closePaymentConfirmationModal();
    })
    .off("click.saveOrderPayment", ".payment-confirmation-save")
    .on("click.saveOrderPayment", ".payment-confirmation-save", function () {
      const $saveButton = $(this);
      const $modal = $saveButton.closest(".payment-confirmation-overlay");
      const orderId = $modal.find(".payment-confirmation-order-id").val();
      const receivedAmount = String($modal.find(".payment-confirmation-received").val() || "").trim();
      const amountPattern = /^\d+(?:[.,]\d{1,2})?$/;
      const amountNumber = Number(receivedAmount.replace(",", "."));
      const $error = $modal.find(".payment-confirmation-error");

      if (!amountPattern.test(receivedAmount) || !Number.isFinite(amountNumber) || amountNumber <= 0) {
        $error.text("Enter a valid received amount greater than zero, with no more than 2 decimal places.").show();
        $modal.find(".payment-confirmation-received").trigger("focus");
        return;
      }

      $error.hide().text("");
      $saveButton.prop("disabled", true);
      $.ajax({
        url: "scripts/orders/confirm_order_payment.php",
        method: "POST",
        dataType: "json",
        data: { order_id: orderId, received_amount: receivedAmount },
        success: function (resp) {
          if (!resp || !resp.ok) {
            $error.text(resp && resp.error ? resp.error : "Payment confirmation failed").show();
            $saveButton.prop("disabled", false);
            return;
          }

          closePaymentConfirmationModal();
          refreshOrderAfterWorkflowChange(orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          $error.text("Payment confirmation request failed").show();
          $saveButton.prop("disabled", false);
        },
      });
    });

  $(document)
    .off("keydown.confirmOrderPaymentModal")
    .on("keydown.confirmOrderPaymentModal", function (e) {
      const $modal = $("#paymentConfirmationModal.is-open");
      if (!$modal.length) return;

      if (e.key === "Escape") {
        e.preventDefault();
        closePaymentConfirmationModal();
      } else if (e.key === "Enter" && $(e.target).is(".payment-confirmation-received")) {
        e.preventDefault();
        $modal.find(".payment-confirmation-save").trigger("click");
      }
    });

  $(document)
    .off("click.resumeOrderWorkflow", ".btn-resume-order-workflow")
    .on("click.resumeOrderWorkflow", ".btn-resume-order-workflow", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $button = $(this);
      const orderId = $button.data("order-id");
      if (!orderId) return;

      const confirmed = confirm(
        "Resume automatic workflow?\n\n" +
          "The current manual status may immediately change according to item statuses.",
      );
      if (!confirmed) return;

      $button.prop("disabled", true);
      $.ajax({
        url: "scripts/orders/resume_order_workflow.php",
        method: "POST",
        dataType: "json",
        data: { order_id: orderId },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Workflow resume failed");
            $button.prop("disabled", false);
            return;
          }

          refreshOrderAfterWorkflowChange(orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Workflow resume request failed");
          $button.prop("disabled", false);
        },
      });
    });

  $(document)
    .off("change.orderStatus", ".order-status-select")
    .on("change.orderStatus", ".order-status-select", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $select = $(this);
      const orderId = $select.data("order-id");
      const status = $select.val();
      const prevStatus = (
        $select.data("prev-status") ||
        $select.find("option:selected").data("prev") ||
        ""
      ).toUpperCase();

      if (!orderId || !status) {
        alert("Missing order ID or status");
        return;
      }

      const wasPending =
        prevStatus === "PENDING" ||
        ($select.find('option[value="PENDING"]').length &&
          $select.data("original-status") === "PENDING");

      if (wasPending && status !== "PENDING" && status !== "CANCELLED") {
        alert('Use the "Payment confirmed" button to release this order to production.');
        $select.val("PENDING");
        return;
      }

      $select.prop("disabled", true);

      $.ajax({
        url: "scripts/orders/update_order_status.php",
        method: "POST",
        dataType: "json",
        data: {
          order_id: orderId,
          status: status,
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Status update failed");
            $select.prop("disabled", false);
            return;
          }

          // V profile contexte refreshujeme zoznam (lebo sa mohol zmeniť status badge)
          // + znova otvoríme detail — bez full reload
          refreshOrderAfterWorkflowChange(orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Status update request failed");
          $select.prop("disabled", false);
        },
      });
    });
})();

(function () {
  var ORDER_DETAIL_COUNTRY_CODES = ['AF','AX','AL','DZ','AS','AD','AO','AI','AQ','AG','AR','AM','AW','AU','AT','AZ','BS','BH','BD','BB','BY','BE','BZ','BJ','BM','BT','BO','BQ','BA','BW','BV','BR','IO','BN','BG','BF','BI','CV','KH','CM','CA','KY','CF','TD','CL','CN','CX','CC','CO','KM','CG','CD','CK','CR','CI','HR','CU','CW','CY','CZ','DK','DJ','DM','DO','EC','EG','SV','GQ','ER','EE','SZ','ET','FK','FO','FJ','FI','FR','GF','PF','TF','GA','GM','GE','DE','GH','GI','GR','GL','GD','GP','GU','GT','GG','GN','GW','GY','HT','HM','VA','HN','HK','HU','IS','IN','ID','IR','IQ','IE','IM','IL','IT','JM','JP','JE','JO','KZ','KE','KI','KP','KR','KW','KG','LA','LV','LB','LS','LR','LY','LI','LT','LU','MO','MG','MW','MY','MV','ML','MT','MH','MQ','MR','MU','YT','MX','FM','MD','MC','MN','ME','MS','MA','MZ','MM','NA','NR','NP','NL','NC','NZ','NI','NE','NG','NU','NF','MK','MP','NO','OM','PK','PW','PS','PA','PG','PY','PE','PH','PN','PL','PT','PR','QA','RE','RO','RU','RW','BL','SH','KN','LC','MF','PM','VC','WS','SM','ST','SA','SN','RS','SC','SL','SG','SX','SK','SI','SB','SO','ZA','GS','SS','ES','LK','SD','SR','SJ','SE','CH','SY','TW','TJ','TZ','TH','TL','TG','TK','TO','TT','TN','TR','TM','TC','TV','UG','UA','AE','GB','US','UM','UY','UZ','VU','VE','VN','VG','VI','WF','EH','YE','ZM','ZW','XK'];

  function orderDetailCountryFlagUrl(code) {
    code = String(code || '').toLowerCase();
    if (!/^[a-z]{2}$/.test(code)) return '';
    return 'plugins/flag-icon-css/flags/4x3/' + code + '.svg';
  }

  function orderDetailCountryName(code) {
    code = String(code || '').toUpperCase();
    if (code === 'XK') return 'Kosovo';
    if (typeof Intl !== 'undefined' && Intl.DisplayNames) {
      try {
        return new Intl.DisplayNames(['en'], { type: 'region' }).of(code) || code;
      } catch (error) {}
    }
    return code;
  }

  function normalizeOrderDetailCountryValue(value) {
    var raw = String(value || '').trim();
    var upper = raw.toUpperCase();
    var aliases = {
      UK: 'GB', EN: 'GB', USA: 'US', CAN: 'CA', AUS: 'AU',
      'UNITED STATES': 'US', 'UNITED STATES OF AMERICA': 'US',
      'UNITED KINGDOM': 'GB', 'GREAT BRITAIN': 'GB',
      BOSNIA: 'BA', 'BOSNIA AND HERZEGOVINA': 'BA', 'BOSNIA & HERZEGOVINA': 'BA',
      GERMANY: 'DE', SLOVAKIA: 'SK', 'SLOVAK REPUBLIC': 'SK',
      CZECHIA: 'CZ', 'CZECH REPUBLIC': 'CZ', MEXICO: 'MX',
      AUSTRIA: 'AT', POLAND: 'PL', CANADA: 'CA', AUSTRALIA: 'AU',
      FRANCE: 'FR', ITALY: 'IT', SWITZERLAND: 'CH',
      NETHERLANDS: 'NL', 'THE NETHERLANDS': 'NL', BELGIUM: 'BE', SPAIN: 'ES'
    };
    if (aliases[upper]) return aliases[upper];
    if (/^[A-Z]{2}$/.test(upper)) return upper;
    for (var i = 0; i < ORDER_DETAIL_COUNTRY_CODES.length; i++) {
      var code = ORDER_DETAIL_COUNTRY_CODES[i];
      if (orderDetailCountryName(code).toUpperCase() === upper) return code;
    }
    return upper;
  }

  function orderDetailCountryLabel(code) {
    code = String(code || '').toUpperCase();
    return code ? code + ' - ' + orderDetailCountryName(code) : '';
  }

  function updateOrderDetailCountryFlag(countrySelect) {
    if (!countrySelect) return;
    var wrap = countrySelect.closest('.custom-country-select-wrap');
    if (!wrap) return;
    var flag = wrap.querySelector('[data-country-flag]');
    if (!flag) return;
    var countryCode = normalizeOrderDetailCountryValue(countrySelect.value);
    var flagUrl = orderDetailCountryFlagUrl(countryCode);
    flag.classList.toggle('is-empty', !flagUrl);
    wrap.classList.toggle('no-flag', !flagUrl);
    flag.style.backgroundImage = flagUrl ? 'url("' + flagUrl + '")' : '';
    flag.title = countryCode || '';
  }

  function orderDetailCustomsCountryLabels(panel) {
    if (!panel) return {};
    try {
      var labels = JSON.parse(panel.getAttribute('data-customs-country-labels') || '{}');
      return labels && typeof labels === 'object' ? labels : {};
    } catch (error) {
      return {};
    }
  }

  function updateOrderDetailCustomsIdentifier(panel) {
    if (!panel || !panel.querySelector) return;
    var field = panel.querySelector('[data-customs-identifier-field]');
    if (!field) return;
    var shipping = panel.querySelector('.edit-shipping-country');
    var billing = panel.querySelector('.edit-billing-country');
    var countryCode = normalizeOrderDetailCountryValue(shipping && shipping.value);
    if (!countryCode) countryCode = normalizeOrderDetailCountryValue(billing && billing.value);
    var labels = orderDetailCustomsCountryLabels(panel);
    var required = Object.prototype.hasOwnProperty.call(labels, countryCode);
    var input = field.querySelector('.edit-customs-identifier');
    var label = field.querySelector('[data-customs-identifier-label]');
    field.hidden = !required;
    field.classList.toggle('is-missing', required && (!input || !String(input.value || '').trim()));
    if (label) label.textContent = labels[countryCode] || 'Customs / Tax ID';
  }

  function populateOrderDetailCountrySelect(select) {
    if (!select || select.dataset.countryPopulated === '1') return;
    var current = normalizeOrderDetailCountryValue(select.value);
    var countries = ORDER_DETAIL_COUNTRY_CODES.map(function (code) {
      return { code: code, name: orderDetailCountryName(code) };
    }).sort(function (a, b) {
      return a.name.localeCompare(b.name, 'en');
    });
    select.innerHTML = '';
    var emptyOption = document.createElement('option');
    emptyOption.value = '';
    emptyOption.textContent = select.getAttribute('data-country-placeholder') || 'Country';
    select.appendChild(emptyOption);
    countries.forEach(function (country) {
      var option = document.createElement('option');
      option.value = country.code;
      option.textContent = orderDetailCountryLabel(country.code);
      select.appendChild(option);
    });
    if (current && ORDER_DETAIL_COUNTRY_CODES.indexOf(current) === -1) {
      var legacyOption = document.createElement('option');
      legacyOption.value = current;
      legacyOption.textContent = current;
      select.appendChild(legacyOption);
    }
    select.value = current;
    select.dataset.countryPopulated = '1';
  }

  function updateOrderDetailStateSelect(countrySelect) {
    var panel = countrySelect.closest('.order-header-edit');
    if (!panel) return;
    var type = countrySelect.classList.contains('edit-billing-country') ? 'billing' : 'shipping';
    var field = panel.querySelector('[data-order-detail-state-field="' + type + '"]');
    if (!field) return;
    var select = field.querySelector('select');
    var country = normalizeOrderDetailCountryValue(countrySelect.value);
    if (select.dataset.stateCountry === country) return;
    var current = select.dataset.stateCountry === undefined ? String(select.value || '').trim() : '';
    var options = {};
    try {
      options = JSON.parse(panel.getAttribute('data-state-options') || '{}')[country] || {};
    } catch (error) {}
    select.innerHTML = '';
    var empty = document.createElement('option');
    empty.value = '';
    empty.textContent = 'State / Province';
    select.appendChild(empty);
    Object.keys(options).forEach(function (code) {
      var option = document.createElement('option');
      option.value = code;
      option.textContent = code + ' - ' + options[code];
      select.appendChild(option);
    });
    // Keep unrecognized imported values visible until the user corrects them.
    if (current && !Object.prototype.hasOwnProperty.call(options, current)) {
      var legacy = document.createElement('option');
      legacy.value = current;
      legacy.textContent = current;
      select.appendChild(legacy);
    }
    select.value = current;
    select.dataset.stateCountry = country;
    field.hidden = Object.keys(options).length === 0;
    var row = countrySelect.closest('.custom-country-state-row');
    if (row) row.classList.toggle('has-state', !field.hidden);
    select.disabled = field.hidden;
  }

  function initializeOrderDetailCountrySelects(root) {
    root = root && root.querySelectorAll ? root : document;
    root.querySelectorAll('[data-order-detail-country-select]').forEach(function (countrySelect) {
      if (countrySelect.dataset.countryBound !== '1') {
        countrySelect.dataset.countryBound = '1';
        countrySelect.addEventListener('change', function () {
          countrySelect.value = normalizeOrderDetailCountryValue(countrySelect.value);
          updateOrderDetailCountryFlag(countrySelect);
          updateOrderDetailStateSelect(countrySelect);
          updateOrderDetailCustomsIdentifier(countrySelect.closest('.order-header-edit'));
        });
      }
      populateOrderDetailCountrySelect(countrySelect);
      updateOrderDetailCountryFlag(countrySelect);
      updateOrderDetailStateSelect(countrySelect);
    });
    root.querySelectorAll('.order-header-edit[data-customs-country-labels]').forEach(function (panel) {
      updateOrderDetailCustomsIdentifier(panel);
    });
  }

  window.initializeOrderDetailCountrySelects = initializeOrderDetailCountrySelects;

  $(document)
    .off('input.orderDetailCustomsIdentifier', '.edit-customs-identifier')
    .on('input.orderDetailCustomsIdentifier', '.edit-customs-identifier', function () {
      updateOrderDetailCustomsIdentifier(this.closest('.order-header-edit'));
    });

  $(document)
    .off('focus.orderDetailCountry mousedown.orderDetailCountry', '[data-order-detail-country-select]')
    .on('focus.orderDetailCountry mousedown.orderDetailCountry', '[data-order-detail-country-select]', function () {
      initializeOrderDetailCountrySelects(this.closest('.order-header-edit') || document);
    });

  $(document)
    .off('click.orderDetailCountryEdit', '.btn-edit-order-header')
    .on('click.orderDetailCountryEdit', '.btn-edit-order-header', function () {
      var root = this.closest('.order-detail-card') || this.closest('.detail-wrap') || document;
      window.setTimeout(function () {
        initializeOrderDetailCountrySelects(root);
      }, 0);
    });

  function normalizeFinancialAmountInput(value) {
    return String(value || "").replace(/\s+/g, "").replace(",", ".");
  }

  function isValidFinancialAmount(value, allowZero) {
    var normalized = normalizeFinancialAmountInput(value);
    if (!/^\d+(?:\.\d{1,2})?$/.test(normalized)) return false;
    var amount = Number(normalized);
    return Number.isFinite(amount) && (allowZero ? amount >= 0 : amount > 0);
  }

  function ensureFinancialAdjustmentModal() {
    var $modal = $("#orderFinancialAdjustmentModal");
    if ($modal.length) return $modal;

    if (!$("#orderFinancialAdjustmentModalStyles").length) {
      $("<style>", { id: "orderFinancialAdjustmentModalStyles" })
        .text(
          ".order-financial-adjustment-overlay{position:fixed;inset:0;z-index:2050;display:none;align-items:center;justify-content:center;padding:1rem;background:rgba(0,0,0,.72)}" +
            ".order-financial-adjustment-overlay.is-open{display:flex}" +
            ".order-financial-adjustment-dialog{width:100%;max-width:520px;background:#343a40;color:#f8f9fa;border:1px solid #6c757d;border-radius:.35rem;box-shadow:0 1rem 3rem rgba(0,0,0,.5)}" +
            ".order-financial-adjustment-header,.order-financial-adjustment-footer{display:flex;align-items:center;padding:1rem;border-color:#6c757d}" +
            ".order-financial-adjustment-header{justify-content:space-between;border-bottom:1px solid #6c757d}" +
            ".order-financial-adjustment-footer{justify-content:flex-end;gap:.5rem;border-top:1px solid #6c757d}" +
            ".order-financial-adjustment-body{padding:1rem}" +
            ".order-financial-adjustment-close{border:0;background:transparent;color:#fff;font-size:1.5rem;line-height:1;cursor:pointer}" +
            ".order-financial-adjustment-overlay label{font-size:.8rem;text-transform:uppercase;color:#9ecfe0;margin-bottom:.25rem}" +
            ".order-financial-adjustment-error{display:none;margin-top:.75rem}"
        )
        .appendTo("head");
    }

    $modal = $(
      '<div id="orderFinancialAdjustmentModal" class="order-financial-adjustment-overlay" aria-hidden="true">' +
        '<div class="order-financial-adjustment-dialog" role="dialog" aria-modal="true" aria-labelledby="orderFinancialAdjustmentTitle">' +
          '<div class="order-financial-adjustment-header">' +
            '<h5 id="orderFinancialAdjustmentTitle" class="mb-0">Add payment / refund</h5>' +
            '<button type="button" class="order-financial-adjustment-close" aria-label="Close">×</button>' +
          '</div>' +
          '<div class="order-financial-adjustment-body">' +
            '<input type="hidden" class="order-financial-adjustment-order-id">' +
            '<div class="form-row">' +
              '<div class="form-group col-md-4">' +
                '<label>Type</label>' +
                '<select class="form-control form-control-sm bg-dark text-light border-secondary order-financial-adjustment-type">' +
                  '<option value="PAYMENT">Payment</option>' +
                  '<option value="REFUND">Refund</option>' +
                '</select>' +
              '</div>' +
              '<div class="form-group col-md-4">' +
                '<label>Gateway</label>' +
                '<select class="form-control form-control-sm bg-dark text-light border-secondary order-financial-adjustment-gateway">' +
                  '<option value="">Select gateway</option>' +
                  '<option value="PayPal">PayPal</option>' +
                  '<option value="Bank Transfer">Bank Transfer</option>' +
                  '<option value="Credit Card">Credit Card</option>' +
                  '<option value="Cash">Cash</option>' +
                '</select>' +
              '</div>' +
              '<div class="form-group col-md-4">' +
                '<label>Reference</label>' +
                '<input type="text" class="form-control form-control-sm bg-dark text-light border-secondary order-financial-adjustment-reference" placeholder="Payment reference">' +
              '</div>' +
            '</div>' +
            '<div class="form-group">' +
              '<label for="orderFinancialAdjustmentEffect">Order value</label>' +
              '<select id="orderFinancialAdjustmentEffect" class="form-control form-control-sm bg-dark text-light border-secondary order-financial-adjustment-effect" aria-describedby="orderFinancialAdjustmentEffectHelp">' +
                '<option value="0">Payment for items already in the order</option>' +
                '<option value="1">Extra charge without an item</option>' +
              '</select>' +
              '<small id="orderFinancialAdjustmentEffectHelp" class="form-text order-financial-adjustment-effect-help"></small>' +
            '</div>' +
            '<div class="form-group">' +
              '<label>Purpose</label>' +
              '<input type="text" class="form-control form-control-sm bg-dark text-light border-secondary order-financial-adjustment-purpose" placeholder="Extra work / customization / refund">' +
            '</div>' +
            '<div class="form-group mb-0">' +
              '<label>Amount</label>' +
              '<div class="input-group input-group-sm">' +
                '<input type="text" class="form-control bg-dark text-light border-secondary order-financial-adjustment-amount" placeholder="0.00">' +
                '<div class="input-group-append"><span class="input-group-text bg-info border-info text-white">EUR</span></div>' +
              '</div>' +
            '</div>' +
            '<div class="alert alert-danger py-2 order-financial-adjustment-error"></div>' +
          '</div>' +
          '<div class="order-financial-adjustment-footer">' +
            '<button type="button" class="btn btn-sm btn-secondary order-financial-adjustment-cancel">Cancel</button>' +
            '<button type="button" class="btn btn-sm btn-info order-financial-adjustment-save">Save</button>' +
          '</div>' +
        '</div>' +
      '</div>'
    ).appendTo("body");

    return $modal;
  }

  function updateFinancialAdjustmentEffectLabels($modal) {
    var refund = $modal.find(".order-financial-adjustment-type").val() === "REFUND";
    var $effect = $modal.find(".order-financial-adjustment-effect");
    $effect.find('option[value="0"]').text(refund
      ? "Refund only (order value already corrected)"
      : "Payment for items already in the order");
    $effect.find('option[value="1"]').text(refund
      ? "Refund and reduce order value"
      : "Extra charge without an item");
    $modal.find(".order-financial-adjustment-effect-help").text(refund
      ? "Use refund only if removing or editing an item already reduced the order value. Otherwise choose to reduce the value here."
      : "Payment for existing items keeps the order value unchanged. Extra shipping or design work without an item increases it by this amount.");
  }

  function closeFinancialAdjustmentModal() {
    $("#orderFinancialAdjustmentModal").removeClass("is-open").attr("aria-hidden", "true");
  }

  function refreshFinancialOrderDetail(orderId) {
    orderId = parseInt(orderId, 10) || 0;
    if (!orderId) {
      location.reload();
      return;
    }

    var $currentCard = $('[data-order-financial-card][data-order-id="' + orderId + '"]').first();
    if (!$currentCard.length) {
      refreshOrderDetail(orderId);
      return;
    }

    $currentCard.addClass("is-refreshing").css("opacity", ".55");

    $.post(
      "scripts/orders/get_order_detail.php",
      { order_id: orderId },
      function (res) {
        if (!res || !res.ok || !res.html) {
          refreshOrderDetail(orderId);
          return;
        }

        var $fresh = $("<div>").html(res.html);
        var $freshCard = $fresh.find('[data-order-financial-card][data-order-id="' + orderId + '"]').first();
        if (!$freshCard.length) {
          refreshOrderDetail(orderId);
          return;
        }

        $currentCard.replaceWith($freshCard);
      },
      "json",
    ).fail(function () {
      refreshOrderDetail(orderId);
    });
  }

  $(document)
    .off("click.saveFinancialTotal", ".btn-save-financial-total")
    .on("click.saveFinancialTotal", ".btn-save-financial-total", function (e) {
      e.preventDefault();
      e.stopPropagation();

      var $btn = $(this);
      var $card = $btn.closest("[data-order-financial-card]");
      var orderId = parseInt($btn.data("order-id") || $card.data("order-id"), 10) || 0;
      var $input = $card.find(".order-financial-total-input").first();
      var value = String($input.val() || "").trim();

      if (!orderId) return;
      if (!isValidFinancialAmount(value, true)) {
        alert("Enter a valid total value with max 2 decimal places.");
        $input.trigger("focus").select();
        return;
      }

      $btn.prop("disabled", true).text("Saving...");
      $.ajax({
        url: "scripts/orders/update_order_financial_total.php",
        method: "POST",
        dataType: "json",
        data: {
          order_id: orderId,
          total_value: value,
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Financial total save failed");
            $btn.prop("disabled", false).text("Save");
            return;
          }

          refreshFinancialOrderDetail(orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Financial total save request failed");
          $btn.prop("disabled", false).text("Save");
        },
      });
    })
    .off("click.resetFinancialTotal", ".btn-reset-financial-total")
    .on("click.resetFinancialTotal", ".btn-reset-financial-total", function (e) {
      e.preventDefault();
      e.stopPropagation();

      var $btn = $(this);
      var orderId = parseInt($btn.data("order-id"), 10) || 0;
      if (!orderId) return;
      if (!confirm("Reset manual total value?")) return;

      $btn.prop("disabled", true).text("Resetting...");
      $.ajax({
        url: "scripts/orders/update_order_financial_total.php",
        method: "POST",
        dataType: "json",
        data: { order_id: orderId, reset: 1 },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Financial total reset failed");
            $btn.prop("disabled", false).text("Reset");
            return;
          }

          refreshFinancialOrderDetail(orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Financial total reset request failed");
          $btn.prop("disabled", false).text("Reset");
        },
      });
    })
    .off("click.openFinancialAdjustment", ".btn-add-financial-adjustment")
    .on("click.openFinancialAdjustment", ".btn-add-financial-adjustment", function (e) {
      e.preventDefault();
      e.stopPropagation();

      var orderId = parseInt($(this).data("order-id"), 10) || 0;
      if (!orderId) return;

      var $modal = ensureFinancialAdjustmentModal();
      $modal.find(".order-financial-adjustment-order-id").val(orderId);
      $modal.find(".order-financial-adjustment-type").val("PAYMENT");
      $modal.find(".order-financial-adjustment-effect").val("0");
      updateFinancialAdjustmentEffectLabels($modal);
      $modal.find(".order-financial-adjustment-gateway").val("");
      $modal.find(".order-financial-adjustment-reference").val("");
      $modal.find(".order-financial-adjustment-purpose").val("");
      $modal.find(".order-financial-adjustment-amount").val("");
      $modal.find(".order-financial-adjustment-error").hide().text("");
      $modal.find(".order-financial-adjustment-save").prop("disabled", false).text("Save");
      $modal.addClass("is-open").attr("aria-hidden", "false");
      setTimeout(function () {
        $modal.find(".order-financial-adjustment-gateway").trigger("focus");
      }, 0);
    })
    .off("change.financialAdjustmentEffect", ".order-financial-adjustment-effect-edit")
    .on("change.financialAdjustmentEffect", ".order-financial-adjustment-effect-edit", function () {
      var $select = $(this);
      var original = $select.attr("data-original-value");
      var effect = $select.val();
      $select.prop("disabled", true);
      $.ajax({
        url: "scripts/orders/update_order_financial_adjustment_effect.php",
        method: "POST",
        dataType: "json",
        data: { id: $select.data("id"), affects_order_total: effect },
        success: function (resp) {
          $select.prop("disabled", false);
          if (!resp || !resp.ok) {
            $select.val(original);
            alert(resp && resp.error ? resp.error : "Payment classification update failed");
            return;
          }
          $select.attr("data-original-value", effect);
          refreshFinancialOrderDetail(resp.order_id);
        },
        error: function () {
          $select.val(original).prop("disabled", false);
          alert("Payment classification update request failed");
        },
      });
    })
    .off("change.financialAdjustmentType", ".order-financial-adjustment-type")
    .on("change.financialAdjustmentType", ".order-financial-adjustment-type", function () {
      var $modal = $(this).closest(".order-financial-adjustment-overlay");
      var $purpose = $modal.find(".order-financial-adjustment-purpose");
      if ($(this).val() === "REFUND" && !$purpose.val()) {
        $purpose.val("Refund");
      }
      updateFinancialAdjustmentEffectLabels($modal);
    })
    .off("click.closeFinancialAdjustment", ".order-financial-adjustment-close, .order-financial-adjustment-cancel")
    .on("click.closeFinancialAdjustment", ".order-financial-adjustment-close, .order-financial-adjustment-cancel", function () {
      closeFinancialAdjustmentModal();
    })
    .off("click.saveFinancialAdjustment", ".order-financial-adjustment-save")
    .on("click.saveFinancialAdjustment", ".order-financial-adjustment-save", function () {
      var $save = $(this);
      var $modal = $save.closest(".order-financial-adjustment-overlay");
      var $error = $modal.find(".order-financial-adjustment-error");
      var orderId = $modal.find(".order-financial-adjustment-order-id").val();
      var type = $modal.find(".order-financial-adjustment-type").val();
      var affectsOrderTotal = $modal.find(".order-financial-adjustment-effect").val();
      var gateway = String($modal.find(".order-financial-adjustment-gateway").val() || "").trim();
      var reference = String($modal.find(".order-financial-adjustment-reference").val() || "").trim();
      var purpose = String($modal.find(".order-financial-adjustment-purpose").val() || "").trim();
      var amount = String($modal.find(".order-financial-adjustment-amount").val() || "").trim();

      if (!gateway) {
        $error.text("Select payment gateway.").show();
        $modal.find(".order-financial-adjustment-gateway").trigger("focus");
        return;
      }
      if (!reference) {
        $error.text("Payment reference is required.").show();
        $modal.find(".order-financial-adjustment-reference").trigger("focus");
        return;
      }
      if (!purpose) {
        $error.text("Purpose is required.").show();
        $modal.find(".order-financial-adjustment-purpose").trigger("focus");
        return;
      }
      if (!isValidFinancialAmount(amount, false)) {
        $error.text("Enter a valid amount greater than zero, with max 2 decimal places.").show();
        $modal.find(".order-financial-adjustment-amount").trigger("focus").select();
        return;
      }

      $error.hide().text("");
      $save.prop("disabled", true).text("Saving...");
      $.ajax({
        url: "scripts/orders/add_order_financial_adjustment.php",
        method: "POST",
        dataType: "json",
        data: {
          order_id: orderId,
          type: type,
          affects_order_total: affectsOrderTotal,
          gateway: gateway,
          reference: reference,
          purpose: purpose,
          amount: amount,
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            $error.text(resp && resp.error ? resp.error : "Financial movement save failed").show();
            $save.prop("disabled", false).text("Save");
            return;
          }

          closeFinancialAdjustmentModal();
          refreshFinancialOrderDetail(orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          $error.text("Financial movement save request failed").show();
          $save.prop("disabled", false).text("Save");
        },
      });
    });

  // The financial card is replaced after every AJAX update. Use a capture listener
  // so delete keeps working even when another detail handler stops bubbling.
  if (!window.__orderFinancialDeleteHandlerInstalled) {
    window.__orderFinancialDeleteHandlerInstalled = true;
    document.addEventListener("click", function (e) {
      var button = e.target.closest && e.target.closest(".btn-delete-financial-adjustment");
      if (!button) return;

      e.preventDefault();
      e.stopPropagation();

      var $btn = $(button);
      var id = parseInt(button.getAttribute("data-id"), 10) || 0;
      var orderId = parseInt(button.getAttribute("data-order-id"), 10) || findOpenOrderIdFromElement($btn);
      if (!id) {
        alert("Missing financial movement ID");
        return;
      }
      if (!confirm("Delete this payment/refund movement?")) return;

      $btn.prop("disabled", true);
      $.ajax({
        url: "scripts/orders/delete_order_financial_adjustment.php",
        method: "POST",
        dataType: "json",
        data: { id: id },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : "Financial movement delete failed");
            $btn.prop("disabled", false);
            return;
          }

          refreshFinancialOrderDetail(resp.order_id || orderId);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          alert("Financial movement delete request failed");
          $btn.prop("disabled", false);
        },
      });
    }, true);
  }

  $(document)
    .off("keydown.financialAdjustmentModal")
    .on("keydown.financialAdjustmentModal", function (e) {
      var $modal = $("#orderFinancialAdjustmentModal.is-open");
      if (!$modal.length) return;

      if (e.key === "Escape") {
        e.preventDefault();
        closeFinancialAdjustmentModal();
      } else if (e.key === "Enter" && $(e.target).is("input, select")) {
        e.preventDefault();
        $modal.find(".order-financial-adjustment-save").trigger("click");
      }
    });
  $(function () {
    initializeOrderDetailCountrySelects(document);
  });
})();

// -- Edit header button toggle --
// DOM: btn a .order-header-edit su surodenci — treba ist cez spolocneho rodica

function getHeaderPanel($btn) {
  return $btn.closest(".order-detail-card").find(".order-header-edit").first();
}

function resetEditHeaderBtn($btn) {
  $btn
    .data("mode", "edit")
    .removeClass("btn-warning")
    .addClass("btn-light")
    .html("✏️ Edit header");
}

$(document)
  .off("click.editHeaderToggle", ".btn-edit-order-header")
  .on("click.editHeaderToggle", ".btn-edit-order-header", function () {
    var $btn = $(this);
    // orders.php owns this action in its detail-wrap; this handler covers profile detail.
    if ($btn.closest(".detail-wrap").length) return;
    var mode = $btn.data("mode") || "edit";
    var $panel = getHeaderPanel($btn);

    if (!$panel.length) {
      console.warn("[editHeader] .order-header-edit not found");
      return;
    }

    if (mode === "edit") {
      $btn.closest(".order-detail-card").find(".order-header-summary").stop(true, true).hide();
      $panel.slideDown(150);
      $btn
        .data("mode", "save")
        .removeClass("btn-light")
        .addClass("btn-warning")
        .html("💾 Save changes");
    } else {
      $panel.find(".btn-save-order-header").trigger("click");
    }
  });

$(document)
  .off("click.editHeaderCancel", ".btn-cancel-order-header")
  .on("click.editHeaderCancel", ".btn-cancel-order-header", function () {
    var $panel = $(this).closest(".order-header-edit");
    if ($panel.closest(".detail-wrap").length) return;
    $panel.slideUp(150);
    $panel.closest(".order-detail-card").find(".order-header-summary").stop(true, true).fadeIn(120);
    resetEditHeaderBtn($panel.closest(".order-detail-card").find(".btn-edit-order-header").first());
  });

$(document)
  .off("input.customsDdpAmount", ".edit-customs-ddp-amount")
  .on("input.customsDdpAmount", ".edit-customs-ddp-amount", function () {
    var amount = parseFloat(String($(this).val() || "").replace(",", "."));
    if (amount > 0) {
      $(this).closest(".order-header-edit").find(".edit-customs-ddp-enabled").prop("checked", true);
    }
  });

$(document)
  .off("click.editHeaderSave", ".btn-save-order-header")
  .on("click.editHeaderSave", ".btn-save-order-header", function () {
    var $panel = $(this).closest(".order-header-edit");
    if ($panel.closest(".detail-wrap").length) return;

    var $saveBtn = $(this);
    var orderId = $panel.find(".edit-order-id").val();
    var $editBtn = $panel.closest(".order-detail-card").find(".btn-edit-order-header").first();
    $saveBtn.prop("disabled", true).text("Saving...");

    var payload = {
      order_id: orderId,
      customer_name: $panel.find(".edit-customer-name").val(),
      delivery: $panel.find(".edit-delivery").val(),
      payment: $panel.find(".edit-payment").val(),
      customs_identifier: $panel.find(".edit-customs-identifier").val(),
      customs_ddp_enabled: $panel.find(".edit-customs-ddp-enabled").is(":checked") ? 1 : 0,
      customs_ddp_amount: $panel.find(".edit-customs-ddp-amount").val(),
      customs_ddp_note: $panel.find(".edit-customs-ddp-note").val(),
      "billing[name]": $panel.find(".edit-billing-name").val(),
      "billing[company]": $panel.find(".edit-billing-company").val(),
      "billing[company_id]": $panel.find(".edit-billing-company-id").val(),
      "billing[street]": $panel.find(".edit-billing-street").val(),
      "billing[city]": $panel.find(".edit-billing-city").val(),
      "billing[zip]": $panel.find(".edit-billing-zip").val(),
      "billing[country]": $panel.find(".edit-billing-country").val(),
      "billing[email]": $panel.find(".edit-billing-email").val(),
      "billing[phone]": $panel.find(".edit-billing-phone").val(),
      "shipping[name]": $panel.find(".edit-shipping-name").val(),
      "shipping[company]": $panel.find(".edit-shipping-company").val(),
      "shipping[company_id]": $panel.find(".edit-shipping-company-id").val(),
      "shipping[street]": $panel.find(".edit-shipping-street").val(),
      "shipping[city]": $panel.find(".edit-shipping-city").val(),
      "shipping[zip]": $panel.find(".edit-shipping-zip").val(),
      "shipping[country]": $panel.find(".edit-shipping-country").val(),
      "shipping[email]": $panel.find(".edit-shipping-email").val(),
      "shipping[phone]": $panel.find(".edit-shipping-phone").val(),
    };
    ["billing", "shipping"].forEach(function (type) {
      var $state = $panel.find(".edit-" + type + "-state:enabled");
      if ($state.length) payload[type + "[state]"] = $state.val();
    });
    var $ownerSelect = $panel.find(".edit-owner-employee-id");
    if ($ownerSelect.length && String($ownerSelect.val() || "") !== String($ownerSelect.data("currentOwnerEmployeeId") || "")) {
      payload.owner_employee_id = $ownerSelect.val();
    }

    $.ajax({
      url: "scripts/orders/update_order_header.php",
      method: "POST",
      dataType: "json",
      data: payload,
      success: function (resp) {
        if (!resp || !resp.ok) {
          alert(resp && resp.error ? resp.error : "Save error");
          $saveBtn.prop("disabled", false).text("Save changes");
          return;
        }
        resetEditHeaderBtn($editBtn);
        refreshOrderAfterWorkflowChange(orderId);
      },
      error: function () {
        alert("Save request failed");
        $saveBtn.prop("disabled", false).text("Save changes");
      },
    });
  });

// Send only saved database values; this action does not change the production status.
function transferOrderGraphics(button, confirmed = false) {
  const $button=$(button),$state=$button.siblings('.graphics-transfer-state');
  if(button.disabled)return;
  // Prevent sending a snapshot while visible product fields still have unsaved edits.
  const row=$button.closest('tr'),rows=row.add(row.nextUntil('tr.item-repeat-header-row'));
  const changed=rows.find('input:not([type=hidden]),textarea,select').toArray().some(input=>{
    if(input.disabled)return false;
    if(input.tagName==='SELECT'){const opts=Array.from(input.options),defaults=opts.filter(option=>option.defaultSelected);return opts.some((option,index)=>option.selected!==(defaults.length?option.defaultSelected:(!input.multiple&&index===0)));}
    if(input.type==='checkbox'||input.type==='radio')return input.checked!==input.defaultChecked;
    return input.value!==input.defaultValue;
  });
  if(changed){showOrderActionToast('warning','Save your item changes and reopen the order detail before transferring.');return;}
  if(!confirmed&&!window.confirm('Create a record in Transfer D-base from this Graphics item?'))return;
  button.disabled=true;$state.text('Transferring…');
  $.ajax({url:'scripts/orders/transfer_graphics.php',method:'POST',dataType:'json',data:{item_id:button.dataset.itemId,order_id:button.dataset.orderId,csrf:button.dataset.csrf}})
    .done(response=>{
      if(!response?.ok){button.disabled=false;$state.text(response?.error||'Transfer failed.');return;}
      $button.removeClass('btn-outline-info').addClass('btn-success').html('<i class="fas fa-check"></i> Transferred');
      $state.text(response.transfer.status==='pending'?'Pending':response.transfer.status);
      if(button.dataset.canOpen==='1')$('<a>',{href:'index.php?page=product_transfers&transfer='+Number(response.transfer.id),target:'_blank',rel:'noopener',class:'small d-block',text:'Transfer D-base ↗'}).insertAfter($state);
      showOrderActionToast('success','Graphics transferred to Transfer D-base.');
      if ($button.closest('#quickItemStatusModal').length) refreshDetailAfterQuickItemEdit(button.dataset.orderId);
    }).fail(xhr=>{button.disabled=false;$state.text(xhr.responseJSON?.error||'Transfer failed. Please try again.');});
}

$(document).off('click.graphicsTransfer','.btn-transfer-graphics').on('click.graphicsTransfer','.btn-transfer-graphics',function(){
  transferOrderGraphics(this);
});

function showGraphicsTransferPrompt(button) {
  if (!button.isConnected || button.disabled) return;
  const $quickModal = $(button).closest('#quickItemStatusModal');
  if (!document.getElementById('graphicsTransferPromptStyles')) {
    $('<style>', {id:'graphicsTransferPromptStyles'}).text(
      '.graphics-transfer-prompt{z-index:2050}' +
      '.graphics-transfer-prompt .modal-dialog{max-width:440px}' +
      '.graphics-transfer-prompt .modal-content{background:#b91c1c;color:#fff;border:2px solid #ef4444;border-radius:12px;box-shadow:0 20px 60px rgba(0,0,0,.5)}' +
      '.graphics-transfer-prompt .modal-body{padding:2rem 1.5rem;text-align:center}' +
      '.graphics-transfer-prompt .graphics-transfer-exclamation{font-size:7rem;line-height:1;font-weight:800;margin-bottom:1rem}' +
      '.graphics-transfer-prompt h2{font-size:2rem;font-weight:700;margin:0}' +
      '.graphics-transfer-prompt .modal-footer{border-top:1px solid rgba(255,255,255,.25);justify-content:center;gap:.5rem;padding:1.25rem}' +
      '.graphics-transfer-prompt .btn{min-width:120px;font-weight:600}'
    ).appendTo('head');
  }
  const titleId = 'graphicsTransferPromptTitle-' + button.dataset.orderId + '-' + button.dataset.itemId;
  const $modal = $(
    '<div class="modal graphics-transfer-prompt" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="' + titleId + '">' +
      '<div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content">' +
        '<div class="modal-body"><div class="graphics-transfer-exclamation" aria-hidden="true">!</div>' +
          '<h2 id="' + titleId + '">Transfer done for this order ?</h2></div>' +
        '<div class="modal-footer"><button type="button" class="btn btn-light graphics-transfer-confirm">Transfer</button>' +
          '<button type="button" class="btn btn-outline-light graphics-transfer-cancel">No</button></div>' +
      '</div></div></div>'
  ).appendTo('body');
  let confirmed = false;
  $modal.on('click', '.graphics-transfer-confirm', function () {
    confirmed = true;
    $(this).prop('disabled', true);
    $modal.modal('hide');
  });
  $modal.on('click', '.graphics-transfer-cancel', function () {
    $modal.modal('hide');
  });
  $modal.one('shown.bs.modal', function () {
    $modal.find('.graphics-transfer-cancel').trigger('focus');
  });
  $modal.one('hidden.bs.modal', function () {
    $modal.modal('dispose').remove();
    // The red dialog is the confirmation; the original row button keeps its own confirm.
    if (confirmed && button.isConnected) transferOrderGraphics(button, true);
    function restoreFocus() {
      const focusTarget = button.disabled ? $(button).closest('tr, [data-quick-status-item]').find('.item-status-select:visible').get(0) : button;
      if (focusTarget && focusTarget.isConnected) focusTarget.focus();
    }
    if ($quickModal.length) $quickModal.one('shown.bs.modal', restoreFocus).modal('show');
    else restoreFocus();
  });
  // Orders loads Bootstrap 4 and 5; Bootstrap 5 ignores the legacy show option.
  // Explicit show/hide calls work with either registered jQuery modal plugin.
  function openPrompt() {
    $modal.modal({backdrop:'static', keyboard:true, show:false}).modal('show');
  }
  if ($quickModal.length) $quickModal.one('hidden.bs.modal', openPrompt).modal('hide');
  else openPrompt();
}

(function () {
  let draft = null;
  const endpoint = "scripts/orders/customer_email.php";

  function emailModal() {
    let $modal = $("#orderCustomerEmailModal");
    if ($modal.length) return $modal;
    $modal = $(`
      <div class="modal fade" id="orderCustomerEmailModal" tabindex="-1" role="dialog" aria-labelledby="orderCustomerEmailTitle">
        <div class="modal-dialog modal-lg" role="document">
          <form class="modal-content bg-dark text-light">
            <div class="modal-header border-secondary">
              <h5 class="modal-title" id="orderCustomerEmailTitle"><i class="fas fa-envelope mr-2" aria-hidden="true"></i>Compose email</h5>
              <button type="button" class="close text-light" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
              <div id="orderCustomerEmailSendNotice" class="alert alert-warning py-2" role="status" hidden></div>
              <div id="orderCustomerEmailFeedback" role="status" hidden></div>
              <div class="form-group">
                <label for="orderCustomerEmailRecipient">To</label>
                <input id="orderCustomerEmailRecipient" class="form-control" type="email" readonly>
              </div>
              <div class="form-group">
                <label for="orderCustomerEmailSubject">Subject</label>
                <input id="orderCustomerEmailSubject" class="form-control" type="text" readonly>
              </div>
              <div class="form-group">
                <label for="orderCustomerEmailTemplate">Template</label>
                <select id="orderCustomerEmailTemplate" class="form-control"></select>
                <div id="orderCustomerEmailTemplateActions" class="mt-2" hidden>
                  <button type="button" id="orderCustomerEmailEditTemplate" class="btn btn-sm btn-outline-info" aria-controls="orderCustomerEmailTemplateEditor">Edit template</button>
                  <button type="button" id="orderCustomerEmailDeleteTemplate" class="btn btn-sm btn-outline-danger ml-1">Delete template</button>
                </div>
              </div>
              <div id="orderCustomerEmailMessage" class="form-group mb-0">
                <label for="orderCustomerEmailBody">Message</label>
                <textarea id="orderCustomerEmailBody" class="form-control" rows="10" maxlength="20000" required></textarea>
              </div>
              <section id="orderCustomerEmailTemplateEditor" class="border border-secondary rounded p-3" aria-labelledby="orderCustomerEmailTemplateTitle" hidden>
                <h6 id="orderCustomerEmailTemplateTitle"></h6>
                <div class="form-row">
                  <div class="form-group col-sm-8">
                    <label for="orderCustomerEmailTemplateName">Template name</label>
                    <input id="orderCustomerEmailTemplateName" type="text" class="form-control" maxlength="100">
                  </div>
                  <div class="form-group col-sm-4">
                    <label for="orderCustomerEmailVisibility">Visibility</label>
                    <select id="orderCustomerEmailVisibility" class="form-control">
                      <option value="private">Private</option>
                      <option value="public">Public</option>
                    </select>
                  </div>
                </div>
                <div class="form-group">
                  <label for="orderCustomerEmailTemplateBody">Template text</label>
                  <textarea id="orderCustomerEmailTemplateBody" class="form-control" rows="8" maxlength="20000"></textarea>
                  <div class="mt-2">
                    <span class="small text-muted mr-1">Insert field</span>
                    <button type="button" class="btn btn-xs btn-outline-info js-customer-email-insert-field" data-token="{{customer_name}}" aria-label="Insert customer name">Customer name</button>
                    <button type="button" class="btn btn-xs btn-outline-info js-customer-email-insert-field" data-token="{{order_number}}" aria-label="Insert order number">Order number</button>
                  </div>
                </div>
                <button type="button" id="orderCustomerEmailSaveTemplate" class="btn btn-sm btn-info">Save template</button>
                <button type="button" id="orderCustomerEmailCancelTemplate" class="btn btn-sm btn-secondary ml-1">Cancel template</button>
              </section>
            </div>
            <div class="modal-footer border-secondary">
              <button type="button" id="orderCustomerEmailShowTemplateEditor" class="btn btn-outline-info mr-auto" aria-expanded="false" aria-controls="orderCustomerEmailTemplateEditor">Save as template</button>
              <button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal">Cancel</button>
              <button type="submit" id="orderCustomerEmailSend" class="btn btn-primary"><i class="fas fa-paper-plane mr-1" aria-hidden="true"></i> Send email</button>
            </div>
          </form>
        </div>
      </div>
    `).appendTo(document.body);
    $modal.on("hide.bs.modal", function (event) {
      if (draft && draft.busy) event.preventDefault();
    });
    $modal.on("hidden.bs.modal", function () {
      if (draft && draft.trigger.isConnected) draft.trigger.focus();
      draft = null;
    });
    return $modal;
  }

  function feedback(type, message) {
    $("#orderCustomerEmailFeedback")
      .attr("class", "alert alert-" + type + " py-2")
      .text(message)
      .prop("hidden", !message);
  }

  function updateControls() {
    const disabled = !draft || !draft.requestId || draft.busy;
    const editorOpen = !!(draft && draft.templateEditor);
    const template = selectedTemplate();
    $("#orderCustomerEmailTemplate,#orderCustomerEmailBody,#orderCustomerEmailShowTemplateEditor").prop("disabled", disabled || editorOpen);
    $("#orderCustomerEmailTemplateActions").prop("hidden", editorOpen || !template || !template.can_manage);
    $("#orderCustomerEmailEditTemplate,#orderCustomerEmailDeleteTemplate").prop("disabled", disabled);
    $("#orderCustomerEmailMessage").prop("hidden", editorOpen);
    $("#orderCustomerEmailTemplateEditor").prop("hidden", !editorOpen);
    $("#orderCustomerEmailShowTemplateEditor").attr("aria-expanded", String(editorOpen));
    $("#orderCustomerEmailTemplateName,#orderCustomerEmailVisibility,#orderCustomerEmailTemplateBody," +
      "#orderCustomerEmailSaveTemplate,#orderCustomerEmailCancelTemplate,.js-customer-email-insert-field").prop("disabled", disabled || !editorOpen);
    $("#orderCustomerEmailSend").prop("disabled", disabled || editorOpen || !draft.canSend);
  }

  function selectedTemplate() {
    const templateId = $("#orderCustomerEmailTemplate").val();
    return draft && draft.templates.find((entry) => String(entry.id) === templateId);
  }

  function renderTemplateBody(body) {
    return body.replace(/\{\{(customer_name|order_number)\}\}/g, (token, field) => draft.templateFields[field] || token);
  }

  function renderTemplates(selectedId = "") {
    const $select = $("#orderCustomerEmailTemplate").empty().append(new Option("Select a template", ""));
    const groups = {
      public: $("<optgroup>", { label: "Public templates" }),
      private: $("<optgroup>", { label: "My private templates" }),
    };
    draft.templates.forEach(function (template) {
      groups[template.visibility].append(new Option(template.name, String(template.id)));
    });
    Object.values(groups).forEach(function ($group) {
      if ($group.children().length) $select.append($group);
    });
    $select.val(String(selectedId));
  }

  function openTemplateEditor(template = {}) {
    const selected = selectedTemplate();
    const message = $("#orderCustomerEmailBody").val();
    const source = selected && message === renderTemplateBody(selected.body) ? selected.body : message;
    draft.templateEditor = template;
    $("#orderCustomerEmailTemplateTitle").text(template.id ? "Edit template" : "Save as template");
    $("#orderCustomerEmailTemplateName").val(template.name || "");
    $("#orderCustomerEmailVisibility").val(template.visibility || "private");
    $("#orderCustomerEmailTemplateBody").val(template.body ?? source);
    $("#orderCustomerEmailSaveTemplate").text(template.id ? "Save changes" : "Save template");
    updateControls();
    $("#orderCustomerEmailTemplateName").trigger("focus");
  }

  function closeTemplateEditor() {
    const focusTarget = draft.templateEditor.id ? "#orderCustomerEmailEditTemplate" : "#orderCustomerEmailShowTemplateEditor";
    draft.templateEditor = null;
    updateControls();
    $(focusTarget).trigger("focus");
  }

  function submitDraftAction(action, values) {
    return $.ajax({
      url: endpoint,
      method: "POST",
      dataType: "json",
      data: $.extend({
        action: action,
        order_id: draft.orderId,
        csrf_token: draft.csrf,
        request_id: draft.requestId,
      }, values),
    });
  }

  $(document).off("click.customerEmail", ".js-order-customer-email").on("click.customerEmail", ".js-order-customer-email", function (event) {
    event.preventDefault();
    event.stopPropagation();
    if (draft && draft.busy) return;
    const $modal = emailModal();
    const current = {
      trigger: this,
      orderId: this.dataset.orderId,
      csrf: this.dataset.csrfToken,
      requestId: "",
      templates: [],
      templateFields: {},
      templateEditor: null,
      canSend: false,
      busy: false,
    };
    draft = current;
    $modal.find("form")[0].reset();
    const $sendNotice = $("#orderCustomerEmailSendNotice").text("").prop("hidden", true);
    renderTemplates();
    feedback("info", "Loading email settings…");
    updateControls();
    $modal.modal("show", this);
    submitDraftAction("compose").done(function (response) {
      if (draft !== current) return;
      current.requestId = response.request_id;
      current.templates = response.templates;
      current.templateFields = response.template_fields || {};
      current.canSend = response.can_send;
      $("#orderCustomerEmailRecipient").val(response.recipient);
      $("#orderCustomerEmailSubject").val(response.subject);
      renderTemplates();
      $sendNotice.text(response.send_unavailable_reason || "Sending customer email is unavailable in this environment.")
        .prop("hidden", current.canSend);
      feedback("info", "");
      updateControls();
    }).fail(function (xhr) {
      if (draft !== current) return;
      feedback("danger", orderActionMessage(parseOrderActionError(xhr), "Could not open the email editor."));
    });
  });

  $(document).off("change.customerEmail", "#orderCustomerEmailTemplate").on("change.customerEmail", "#orderCustomerEmailTemplate", function () {
    const template = selectedTemplate();
    if (template) {
      $("#orderCustomerEmailBody").val(renderTemplateBody(template.body));
      const missingName = !draft.templateFields.customer_name && template.body.includes("{{customer_name}}");
      feedback("warning", missingName ? "This order has no customer name. Replace {{customer_name}} before sending." : "");
    }
    updateControls();
  });

  $(document).off("click.customerEmail", "#orderCustomerEmailShowTemplateEditor").on("click.customerEmail", "#orderCustomerEmailShowTemplateEditor", function () {
    if (draft && !draft.busy && draft.requestId) openTemplateEditor();
  });

  $(document).off("click.customerEmail", "#orderCustomerEmailEditTemplate").on("click.customerEmail", "#orderCustomerEmailEditTemplate", function () {
    const template = selectedTemplate();
    if (template && template.can_manage && !draft.busy) openTemplateEditor(template);
  });

  $(document).off("click.customerEmail", "#orderCustomerEmailCancelTemplate").on("click.customerEmail", "#orderCustomerEmailCancelTemplate", function () {
    if (draft && draft.templateEditor && !draft.busy) closeTemplateEditor();
  });

  $(document).off("click.customerEmail", ".js-customer-email-insert-field").on("click.customerEmail", ".js-customer-email-insert-field", function () {
    if (!draft || !draft.templateEditor || draft.busy) return;
    const field = document.getElementById("orderCustomerEmailTemplateBody");
    field.setRangeText(this.dataset.token, field.selectionStart, field.selectionEnd, "end");
    field.focus();
  });

  $(document).off("keydown.customerEmail", "#orderCustomerEmailTemplateName").on("keydown.customerEmail", "#orderCustomerEmailTemplateName", function (event) {
    if (event.key === "Enter") {
      event.preventDefault();
      $("#orderCustomerEmailSaveTemplate").trigger("click");
    }
  });

  $(document).off("click.customerEmail", "#orderCustomerEmailSaveTemplate").on("click.customerEmail", "#orderCustomerEmailSaveTemplate", function () {
    if (!draft || draft.busy || !draft.templateEditor) return;
    const current = draft;
    const original = current.templateEditor;
    const name = $("#orderCustomerEmailTemplateName").val().trim();
    const body = $("#orderCustomerEmailTemplateBody").val();
    if (!name || !body.trim()) {
      feedback("warning", "Enter a template name and a message.");
      return;
    }
    current.busy = true;
    feedback("info", "Saving template…");
    updateControls();
    submitDraftAction(original.id ? "update_template" : "save_template", {
      template_id: original.id || "",
      name: name,
      visibility: $("#orderCustomerEmailVisibility").val(),
      body: body,
    })
      .done(function (response) {
        const saved = response.template;
        if (original.id) {
          current.templates = current.templates.map((entry) => entry.id === original.id ? saved : entry);
          const $message = $("#orderCustomerEmailBody");
          if ($message.val() === renderTemplateBody(original.body)) $message.val(renderTemplateBody(saved.body));
        } else {
          current.templates.push(saved);
        }
        renderTemplates(original.id || $("#orderCustomerEmailTemplate").val());
        current.busy = false;
        closeTemplateEditor();
        feedback("success", "Template saved.");
      }).fail(function (xhr) {
        feedback("danger", orderActionMessage(parseOrderActionError(xhr), "Could not save the template."));
      }).always(function () {
        current.busy = false;
        updateControls();
      });
  });

  $(document).off("click.customerEmail", "#orderCustomerEmailDeleteTemplate").on("click.customerEmail", "#orderCustomerEmailDeleteTemplate", function () {
    const template = selectedTemplate();
    if (!template || !template.can_manage || draft.busy || !window.confirm('Delete template "' + template.name + '"?')) return;
    const current = draft;
    current.busy = true;
    feedback("info", "Deleting template…");
    updateControls();
    submitDraftAction("delete_template", { template_id: template.id }).done(function (response) {
      current.templates = current.templates.filter((entry) => entry.id !== template.id);
      renderTemplates();
      current.busy = false;
      updateControls();
      $("#orderCustomerEmailTemplate").trigger("focus");
      feedback("success", response.message);
    }).fail(function (xhr) {
      current.busy = false;
      feedback("danger", orderActionMessage(parseOrderActionError(xhr), "Could not delete the template."));
      updateControls();
    });
  });

  $(document).off("submit.customerEmail", "#orderCustomerEmailModal form").on("submit.customerEmail", "#orderCustomerEmailModal form", function (event) {
    event.preventDefault();
    if (!draft || draft.busy || draft.templateEditor || !draft.requestId || !draft.canSend) return;
    const current = draft;
    const body = $("#orderCustomerEmailBody").val();
    if (!body.trim()) {
      feedback("warning", "Enter a message before sending.");
      return;
    }
    current.busy = true;
    feedback("info", "Sending email…");
    updateControls();
    submitDraftAction("send", { body: body }).done(function (response) {
      current.busy = false;
      current.canSend = false;
      $("#orderCustomerEmailModal").modal("hide");
      showOrderActionToast("success", response.message, "Customer email");
    }).fail(function (xhr) {
      current.busy = false;
      const response = parseOrderActionError(xhr);
      if (response && response.reopen) current.canSend = false;
      feedback("danger", orderActionMessage(response, "Could not confirm submission. Retry to check the status of this message."));
      updateControls();
    });
  });
})();
