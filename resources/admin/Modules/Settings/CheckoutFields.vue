<template>
  <SettingsPage
      class="fct-checkout-fields-wrapp"
      :heading="translate('Checkout Fields')"
      :loading="saving"
      :disabled="isSaving && !saving"
      @on-save="saveFields"
  >
    <AdminNotice/>

    <LayoutSection v-if="fetching">
      <fct-skeleton animated :rows="5"/>
    </LayoutSection>
    <div v-else>
      <div class="fct-checkout-overview">
        <span>
          {{ pluralizeTranslate('%s card', '%s cards', cardList.length, '%s cards') }} ·
          {{ pluralizeTranslate('%s field', '%s fields', totalFieldCount, '%s fields') }} ·
          {{ translate('%s custom', customFieldCount) }}
        </span>
        <fct-button size="small" text data-fct-collapse-all @click="setCollapsed(true)">{{ translate('Collapse all') }}</fct-button>
        <fct-button size="small" text data-fct-expand-all @click="setCollapsed(false)">{{ translate('Expand all') }}</fct-button>
      </div>

      <SortableList
          tag="div"
          class="fct-checkout-cards"
          :model-value="cardList"
          item-key="key"
          :disabled="isSaving"
          :handle-label="card => translate('Reorder %1$s — drag, or use arrow up and down keys', card.title)"
          @update:model-value="saveCardOrder"
      >
        <template #item="{item: card, handle}">
          <section
              :class="['fct-card fct-checkout-card', {'is-collapsed': collapsed[card.key]}]"
              :aria-labelledby="'fct-checkout-card-title-' + card.key"
              :data-fct-card="card.key"
          >
            <div class="fct-checkout-card__head">
              <component :is="handle"/>
              <button
                  type="button"
                  class="fct-checkout-card__toggle"
                  :aria-expanded="collapsed[card.key] ? 'false' : 'true'"
                  :aria-controls="'fct-checkout-card-body-' + card.key"
                  :aria-label="card.title"
                  @click="collapsed[card.key] = !collapsed[card.key]"
              >
                <DynamicIcon name="ChevronDown"/>
              </button>
              <h2 :id="'fct-checkout-card-title-' + card.key" class="fct-checkout-card__title">{{ card.title }}</h2>
              <span class="fct-checkout-card__count">
                {{ pluralizeTranslate('%s field', '%s fields', cardFieldCount(card), '%s fields') }}
              </span>
              <el-tag v-if="card.custom" size="small" effect="plain">{{ translate('Custom card') }}</el-tag>
              <el-tag v-if="card.custom?.show_when?.length" size="small" type="warning" data-fct-card-condition>{{ translate('Shown if…') }}</el-tag>
              <el-tag v-if="card.key === 'business_details' && settings.business_details?.b2b_only_mode?.enabled !== 'yes'" size="small" type="warning">{{ translate('Shown if buying as a business') }}</el-tag>

              <span class="fct-checkout-card__actions">
                <fct-switch
                    v-if="card.key === 'agree_terms' && settings.agree_terms && fields.agree_terms?.can_alter === 'yes'"
                    v-model="settings.agree_terms.enabled"
                    active-value="yes"
                    inactive-value="no"
                    :aria-label="translate('Show Terms and Conditions')"
                    @change="clearRequiredWhenDisabled(settings.agree_terms)"
                />
                <fct-button
                    v-if="['basic_info', 'business_details'].includes(card.key)"
                    size="small"
                    text
                    data-fct-card-info
                    @click="openModal({section: card.key, title: card.title})"
                >
                  {{ translate('Card info') }}
                </fct-button>
                <!-- An add-on's custom card: its "Card settings" (FluentCart Pro: rename, subtitle, hide the title, show condition and delete). -->
                <ExtensionComponent
                    v-if="card.custom"
                    name="settings.checkout_fields.card_settings"
                    :card="card.custom"
                    @rename="title => card.custom.title = title"
                    @show-when="groups => card.custom.show_when = groups"
                    @hide-title="hidden => card.custom.hide_title = hidden"
                    @subtitle="text => card.custom.subtitle = text"
                    @delete-card="removeCustomCard"
                />
              </span>
            </div>

            <div v-show="!collapsed[card.key]" :id="'fct-checkout-card-body-' + card.key" class="fct-checkout-card__body">
              <div v-if="card.key === 'agree_terms' && settings.agree_terms" class="fct-checkout-card__foot">
                <fct-choice
                    v-if="fields.agree_terms?.can_alter === 'yes'"
                    v-model="settings.agree_terms.required"
                    true-value="yes"
                    false-value="no"
                    :disabled="settings.agree_terms.enabled !== 'yes'"
                >
                  {{ translate('Shopper must accept') }}
                </fct-choice>
                <fct-input
                    v-if="settings.agree_terms.hasOwnProperty('text') && settings.agree_terms.enabled === 'yes'"
                    v-model="settings.agree_terms.text"
                    class="fct-checkout-card__terms-text"
                    type="textarea"
                    :aria-label="translate('Terms text')"
                />
              </div>

              <div v-else :class="{'fct-checkout-card-columns': card.sections.length > 1}">
                <div v-for="sectionKey in card.sections" :key="sectionKey" class="fct-checkout-field-section">
                  <h3 v-if="isOrderable(sectionKey)" class="field-heading">{{ formatSectionTitle(sectionKey) }}</h3>

                  <!-- Built-in and add-on fields in one list; each moves only inside its own list. -->
                  <SortableList
                      v-show="!isFieldCard(sectionKey) || cardRows(sectionKey).length"
                      tag="div"
                      class="fct-checkout-fields"
                      :model-value="isFieldCard(sectionKey) ? cardRows(sectionKey) : fieldList(sectionKey)"
                      item-key="key"
                      :disabled="isSaving"
                      :handle-label="row => translate('Reorder %1$s — drag, or use arrow up and down keys', row.label)"
                      @update:model-value="list => setRowOrder(sectionKey, list)"
                  >
                    <template #item="{item: row, handle}">
                      <div v-if="row.uid" class="fct-checkout-field fct-checkout-field--addon">
                        <span class="fct-checkout-field-handle"><component :is="handle"/></span>
                        <ExtensionComponent name="settings.checkout_fields.custom_field" :uid="row.uid"/>
                      </div>
                      <!-- One element per sortable item: the name row holds full, first and last name. -->
                      <div v-else class="fct-checkout-field-row">
                        <!-- Built-in fields keep their inline controls; the empty end slot keeps toggles in the add-on rows' column. -->
                        <div
                            v-for="({key: fieldKey, field}, entryIndex) in row.entries"
                            :key="fieldKey"
                            class="fct-checkout-field"
                            :data-fct-field="sectionKey + '.' + fieldKey"
                        >
                          <span class="fct-checkout-field-handle">
                            <component v-if="entryIndex === 0" :is="handle"/>
                          </span>
                          <span class="fct-checkout-field-type" aria-hidden="true">—</span>
                          <span class="fct-checkout-field-info">
                            <span class="fct-checkout-field-label-wrap">
                              <span :class="['fct-checkout-field-label', {'is-off': shouldDimLabel(sectionKey, fieldKey)}]">{{ field.label }}</span>
                              <template v-if="isVisible(field, fieldKey) && settings[sectionKey][fieldKey].enabled === 'yes'">
                                <el-tag v-if="field.can_alter !== 'yes' || fieldKey === 'first_name'" size="small" type="info">{{ translate('System') }}</el-tag>
                                <el-tag v-if="settings[sectionKey][fieldKey].required === 'yes'" size="small">{{ translate('Required') }}</el-tag>
                              </template>
                            </span>
                            <span v-if="field.help_text" class="fct-checkout-field-info-desc">{{ field.help_text }}</span>
                          </span>
                          <fct-choice
                              v-if="field.can_alter === 'yes' && fieldKey !== 'first_name'"
                              v-model="settings[sectionKey][fieldKey].required"
                              true-value="yes"
                              false-value="no"
                              :disabled="settings[sectionKey][fieldKey].enabled !== 'yes'"
                          >
                            {{ translate('Required') }}
                          </fct-choice>
                          <fct-switch
                              v-if="field.can_alter === 'yes'"
                              v-model="settings[sectionKey][fieldKey].enabled"
                              class="fct-checkout-field-switch"
                              active-value="yes"
                              inactive-value="no"
                              :aria-label="translate('Show %1$s', field.label)"
                              :disabled="isFirstNameDisabled(sectionKey, fieldKey)"
                              @change="clearRequiredWhenDisabled(settings[sectionKey][fieldKey])"
                          />
                        </div>
                      </div>
                    </template>
                  </SortableList>
                </div>
              </div>

              <p v-if="card.key === 'address'" class="fct-checkout-card__note">
                {{ translate('Address fields cannot get custom fields or conditions.') }}
              </p>

              <!-- Fields an add-on keeps for this card (FluentCart Pro: "+ Add field"). -->
              <ExtensionComponent
                  v-if="card.custom || ['basic_info', 'business_details'].includes(card.key)"
                  name="settings.checkout_fields.card_fields"
                  :card-key="card.key"
                  :card="card.custom || {id: card.key, title: card.title}"
                  @fields="fields => setCardFields(card.key, fields)"
              />
            </div>
          </section>
        </template>
      </SortableList>

      <!-- Under the cards: an add-on's "Add card" (FluentCart Pro). -->
      <ExtensionComponent
          name="settings.checkout_fields.add_card"
          :cards="customSections"
          @add="addCustomCard"
      />
    </div>

    <div class="form-section-save-action">
      <fct-button type="primary" @click="saveFields" :loading="saving" :disabled="isSaving && !saving">
        {{ translate('Save') }}
      </fct-button>
    </div>

    <!-- Built-in card info: Cancel puts back what the modal changed. -->
    <fct-dialog
        :model-value="!!modal"
        width="480px"
        append-to-body
        @update:model-value="open => { if (!open) closeModal(false); }"
    >
      <template #header="{titleId, titleClass}">
        <span class="fct-checkout-modal__head">
          <span :id="titleId" :class="titleClass">{{ modal && modal.title }}</span>
          <el-tag size="small" type="info">{{ translate('Built-in') }}</el-tag>
        </span>
      </template>

      <div v-if="modal" class="fct-checkout-modal">
        <p class="fct-checkout-modal__note">
          {{ translate('Built-in cards cannot be renamed or deleted.') }}
          <template v-if="modal.section === 'business_details'">{{ translate('CkFields_Business_Rule') }}</template>
        </p>
        <fct-choice
            v-if="modal.section === 'business_details' && settings.business_details?.b2b_only_mode"
            v-model="settings.business_details.b2b_only_mode.enabled"
            type="radio"
            button
            :label="translate('B2B Only Mode')"
            :help="fields.business_details?.b2b_only_mode?.help_text || ''"
            :options="[{value: 'no', label: translate('Off')}, {value: 'yes', label: translate('On')}]"
            :disabled="isB2BOnlyModeDisabled('business_details', 'b2b_only_mode')"
        />
      </div>

      <template #footer>
        <fct-button @click="closeModal(false)">{{ translate('Cancel') }}</fct-button>
        <fct-button type="primary" data-fct-modal-done @click="closeModal(true)">{{ translate('Done') }}</fct-button>
      </template>
    </fct-dialog>
  </SettingsPage>
</template>

<script type="text/babel">
import translate, {pluralizeTranslate} from "@/utils/translator/Translator";
import SettingsPage from "./Parts/SettingsPage.vue";
import Section from "@/Bits/Components/Layout/Section.vue";
import AdminNotice from "@/Bits/Components/AdminNotice.vue";
import SortableList from "@/Bits/Components/Layout/SortableList.vue";
import ExtensionComponent from "@/Bits/Components/Extension/ExtensionComponent.vue";
import DynamicIcon from "@/Bits/Components/Icons/DynamicIcon.vue";

export default {
  name: 'CheckoutFields',
  components: {
    SettingsPage,
    LayoutSection: Section,
    AdminNotice,
    SortableList,
    ExtensionComponent,
    DynamicIcon
  },
  data() {
    return {
      fields: {},
      settings: {},
      saving: false,
      fetching: false,
      // Card key => true while collapsed; page state only, not saved.
      collapsed: {},
      // The open Card info modal: {section, title}, and its section's settings before it opened.
      modal: null,
      modalSnapshot: null,
      // Saved through save-field-order with the page Save, only for the lists the admin moved.
      addressFieldOrder: {},
      movedAddressSections: [],
      cardOrder: [],
      cardOrderSaving: false,
      cardOrderQueued: false,
      // The card order request chain in flight (with its queued follow-up), for the page Save to wait on.
      cardOrderRequest: null,
      // [{id, title, show_when?, hide_title?, subtitle?}] from the fluent_cart/checkout/custom_sections filter; add-ons add, edit and delete them here.
      customSections: [],
      // Cards added since the page loaded; the server drops them from an order until the page Save stores them.
      unsavedCards: [],
      // Card key => the fields an add-on keeps in that card ({uid, name, label, enabled}), as it reports them.
      cardFields: {},
      // Card key => row keys in order: built-in keys, `custom:<name>` (saved) or `uid:<n>` (moved since loading).
      fieldOrder: {},
      // Add-on field uid => its name when first reported: the saved order knows it by that name.
      loadedNames: {},
    }
  },

  computed: {
    isSaving() {
      return this.saving;
    },
    totalFieldCount() {
      return this.cardList.reduce((total, card) => total + this.cardFieldCount(card), 0);
    },
    customFieldCount() {
      return this.cardList.reduce((total, card) => total + (this.cardFields[card.key] || []).length, 0);
    },
    cardList() {
      const cards = {
        basic_info: {title: translate('Basic Info'), sections: ['basic_info']},
        business_details: {title: translate('Business Details'), sections: ['business_details']},
        address: {title: translate('Billing & Shipping Address'), sections: ['billing_address', 'shipping_address']},
        agree_terms: {title: translate('Terms & Conditions'), sections: ['agree_terms']},
      };
      this.customSections.forEach(card => {
        cards[card.id] = {title: card.title, sections: [card.id], custom: card};
      });
      return this.cardOrder
          .filter(key => cards[key])
          .map(key => ({key, ...cards[key], sections: cards[key].sections.filter(section => this.fields[section] || cards[key].custom)}));
    },
    // B2B Only Mode needs a business field to ask for, built-in or from an add-on.
    hasBusinessField() {
      const businessDetails = this.settings.business_details || {};
      return businessDetails.company_name?.enabled === 'yes'
          || businessDetails.vat_number?.enabled === 'yes'
          || businessDetails.legal_registration_id?.enabled === 'yes'
          || (this.cardFields.business_details || []).some(field => field.enabled);
    }
  },
  watch: {
    'settings.basic_info.last_name.enabled'(newVal) {
      if (newVal === 'yes' && this.settings.basic_info?.first_name?.enabled === 'no') {
        this.settings.basic_info.first_name.enabled = 'yes';
      }
    },
    // On change only: add-on fields report after the page loads, so at load "none" may just mean "not yet".
    hasBusinessField(has) {
      const b2bOnlyMode = this.settings.business_details?.b2b_only_mode;
      if (!has && b2bOnlyMode) {
        b2bOnlyMode.enabled = 'no';
      }
    }
  },
  mounted() {
    this.getFields();
  },

  methods: {
    translate,
    pluralizeTranslate,
    // Rows as the owner sees them: full, first and last name are three. Terms is one field with no list.
    cardFieldCount(card) {
      if (card.key === 'agree_terms') {
        return this.fields.agree_terms ? 1 : 0;
      }
      return card.sections.reduce((total, section) => total + (this.isFieldCard(section) ? this.cardRows(section) : this.fieldList(section))
          .reduce((count, row) => count + (row.uid ? 1 : row.entries.length), 0), 0);
    },
    setCollapsed(collapse) {
      this.collapsed = collapse ? Object.fromEntries(this.cardList.map(card => [card.key, true])) : {};
    },
    openModal(modal) {
      this.modalSnapshot = JSON.stringify(this.settings[modal.section] || {});
      this.modal = modal;
    },
    closeModal(keep) {
      if (!this.modal) {
        return;
      }
      if (!keep) {
        this.settings[this.modal.section] = JSON.parse(this.modalSnapshot);
      }
      this.modal = null;
      this.modalSnapshot = null;
    },
    clearRequiredWhenDisabled(field) {
      if (field && field.enabled !== 'yes' && field.required === 'yes') {
        field.required = 'no';
      }
    },
    isFirstNameDisabled(sectionKey, fieldKey) {
      return sectionKey === 'basic_info' && fieldKey === 'first_name' && this.settings.basic_info?.last_name?.enabled === 'yes';
    },
    isB2BOnlyModeDisabled(sectionKey, fieldKey) {
      return sectionKey === 'business_details' && fieldKey === 'b2b_only_mode' && !this.hasBusinessField;
    },
    shouldDimLabel(sectionKey, fieldKey) {
      if (this.settings?.[sectionKey]?.[fieldKey]?.enabled === 'no') {
        return true;
      }

      if (sectionKey === 'basic_info' && fieldKey === 'full_name') {
        return (
            this.settings.basic_info?.first_name?.enabled === 'yes' ||
            this.settings.basic_info?.last_name?.enabled === 'yes'
        );
      }

      return false;
    },
    isVisible(field, fieldKey) {
      if (fieldKey === 'full_name') {
        if (this.settings.basic_info?.first_name?.enabled !== 'yes' &&
            this.settings.basic_info?.last_name?.enabled !== 'yes'
        ) {
          return true;
        } else {
          return false;
        }
      }
      return true;
    },
    getFields() {
      this.fetching = true;
      this.$get('checkout-fields/get-fields')
          .then(response => {
            this.fields = response.fields || {};
            this.settings = response.settings || {};
            this.addressFieldOrder = response.address_field_order || {};
            this.cardOrder = response.section_order || [];
            this.customSections = response.custom_sections || [];
            this.unsavedCards = [];
            this.fieldOrder = response.field_order || {};
            this.loadedNames = {};
          })
          .catch(errors => {
            this.handleError(errors);
          })
          .finally(() => {
            this.fetching = false;
          });
    },
    saveFields() {
      if (this.isSaving) {
        return;
      }
      this.saving = true;
      // Before the add-ons save: they reload their fields after it, so moved fields lose the ids held here.
      const fieldOrder = this.fieldOrderPayload();
      // Add-ons save their part first (FluentCart Pro: custom fields and cards); each task rejects with {message}.
      const tasks = window.fluent_cart_admin.hooks.applyFilters('fluent_cart_checkout_fields_save', [], {sections: this.customSections});
      Promise.all(tasks)
          .then(() => this.$post('checkout-fields/save-fields', {
            settings: this.settings,
            field_order: fieldOrder
          }))
          // Always, and after any card move still saving, so an older order cannot land after this one.
          .then(response => (this.cardOrderRequest || Promise.resolve()).catch(() => null)
              .then(() => this.$post('checkout-fields/save-field-order', {section: 'section', order: this.cardOrder}))
              .then(() => response))
          .then(response => Promise.all(this.movedAddressSections.map(section => this.$post('checkout-fields/save-field-order', {
            section,
            order: this.addressFieldOrder[section]
          }))).then(() => response))
          .then((response) => {
            this.$notify.success(response.message || this.$t('Settings saved successfully!'));
            this.movedAddressSections = [];
            this.getFields();
          })
          .catch(errors => {
            this.handleError(errors);
          })
          .finally(() => {
            this.saving = false;
          });
    },
    // Saves on every move, like the payment methods list.
    saveCardOrder(list) {
      // The page Save posts the card order it started with; a move now would be lost or half saved.
      if (this.saving) {
        return;
      }
      this.cardOrder = list.map(card => card.key);
      // The page Save posts this order once the new card is stored; saving now would claim a success it is not.
      if (this.cardOrder.some(key => this.unsavedCards.includes(key))) {
        return;
      }
      // Requests can land out of order; one in flight, then the latest order.
      if (this.cardOrderSaving) {
        this.cardOrderQueued = true;
        return;
      }
      this.postCardOrder();
    },
    postCardOrder() {
      this.cardOrderQueued = false;
      // A card added while the move was queued: the page Save posts this order once the card is stored.
      if (this.cardOrder.some(key => this.unsavedCards.includes(key))) {
        this.cardOrderSaving = false;
        return Promise.resolve();
      }
      this.cardOrderSaving = true;
      this.cardOrderRequest = this.$post('checkout-fields/save-field-order', {
        section: 'section',
        order: this.cardOrder
      })
          .then(response => {
            this.cardOrderSaving = false;
            if (this.cardOrderQueued) {
              return this.postCardOrder();
            }
            this.$notify.success(response.message);
          })
          .catch(errors => {
            this.cardOrderSaving = false;
            this.handleError(errors);
            if (this.cardOrderQueued) {
              return this.postCardOrder();
            }
          });
      return this.cardOrderRequest;
    },
    addCustomCard(card) {
      this.customSections.push(card);
      this.cardOrder.push(card.id);
      this.unsavedCards.push(card.id);
    },
    // Saved with the page Save, like the add-on's other changes.
    removeCustomCard(id) {
      this.customSections = this.customSections.filter(card => card.id !== id);
      this.cardOrder = this.cardOrder.filter(key => key !== id);
      delete this.cardFields[id];
    },
    // Basic Info, Business Details and custom cards: one movable list of built-in and add-on fields.
    isFieldCard(sectionKey) {
      return ['basic_info', 'business_details'].includes(sectionKey) || this.customSections.some(card => card.id === sectionKey);
    },
    // Rows in the saved order; rows it leaves out follow. `name` moves full, first and last name together.
    // B2B Only Mode is a setting (in Card info), not a row.
    cardRows(cardKey) {
      const sectionFields = this.fields[cardKey] || {};
      const nameKeys = ['full_name', 'first_name', 'last_name'].filter(key => sectionFields[key]);
      const rows = [];
      if (nameKeys.length) {
        rows.push({key: 'name', label: translate('Name'), entries: nameKeys.map(key => ({key, field: sectionFields[key]}))});
      }
      Object.keys(sectionFields).filter(key => !nameKeys.includes(key) && key !== 'b2b_only_mode').forEach(key => {
        rows.push({key, label: sectionFields[key].label, entries: [{key, field: sectionFields[key]}]});
      });
      (this.cardFields[cardKey] || []).forEach(field => {
        rows.push({key: 'uid:' + field.uid, uid: field.uid, name: field.name, label: field.label});
      });

      const saved = this.fieldOrder[cardKey] || [];
      const rank = (row, index) => {
        const at = row.uid && !saved.includes(row.key) ? saved.indexOf('custom:' + (this.loadedNames[row.uid] || row.name)) : saved.indexOf(row.key);
        return at < 0 ? saved.length + index : at;
      };
      return rows.map((row, index) => ({row, rank: rank(row, index)})).sort((a, b) => a.rank - b.rank).map(entry => entry.row);
    },
    setRowOrder(sectionKey, list) {
      if (this.isFieldCard(sectionKey)) {
        this.fieldOrder[sectionKey] = list.map(row => row.key);
        return;
      }
      this.addressFieldOrder[sectionKey] = list.map(item => item.key);
      if (!this.movedAddressSections.includes(sectionKey)) {
        this.movedAddressSections.push(sectionKey);
      }
    },
    setCardFields(cardKey, fields) {
      fields.forEach(field => {
        if (!(field.uid in this.loadedNames)) {
          this.loadedNames[field.uid] = field.name;
        }
      });
      this.cardFields[cardKey] = fields;
    },
    // Every field card in the order shown, add-on fields by their current name (a name can change before saving).
    fieldOrderPayload() {
      const cards = ['basic_info', 'business_details', ...this.customSections.map(card => card.id)];
      return Object.fromEntries(cards.map(card => [
        card,
        this.cardRows(card).map(row => row.uid ? 'custom:' + row.name : row.key)
      ]));
    },
    isOrderable(sectionKey) {
      return Array.isArray(this.addressFieldOrder[sectionKey]);
    },
    fieldList(sectionKey) {
      return Object.entries(this.orderedFields(sectionKey)).map(([key, field]) => ({key, label: field.label, entries: [{key, field}]}));
    },
    // Saved order first; fields it doesn't name follow in schema order.
    orderedFields(sectionKey) {
      const sectionFields = this.fields[sectionKey] || {};
      const keys = Object.keys(sectionFields);
      const saved = (this.addressFieldOrder[sectionKey] || []).filter(key => keys.includes(key));
      return Object.fromEntries([...saved, ...keys.filter(key => !saved.includes(key))].map(key => [key, sectionFields[key]]));
    },
    formatSectionTitle(key) {
      return key.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
    },
  },
}
</script>
