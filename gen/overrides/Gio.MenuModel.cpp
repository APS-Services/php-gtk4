// Prelude for Gtk4\GMenuModel: the item-index precondition its two item queries share, and the two
// slots that answer an item's attributes and links as a GHashTable (the generator maps none).

namespace {

// g_menu_model_get_item_link() and g_menu_model_get_item_attribute_value() have no defence
// against an index outside the model: a negative one indexes before the item array and
// segfaults, and one past the end reaches g_menu_model_real_*'s `g_assert_not_reached()`,
// which is a g_error() and ends the process. Neither is a CRITICAL a test could survive, so
// the range is checked here - a value the script can build must not end it (CLAUDE.md, "A
// value PHP can build must not end the process"). An item only a PHP override of get_n_items()
// claims is fine: answered_table() answers for it.
bool menu_item_index_is_valid(GMenuModel *self, zend_long item_index) {
  const auto n_items = static_cast<gint>(model_count(self));
  if (item_index < 0 || item_index >= n_items) {
    if (n_items == 0) {
      zend_argument_value_error(1, "cannot be used on an empty menu, " ZEND_LONG_FMT " given",
                                item_index);
    } else {
      zend_argument_value_error(1, "must be between 0 and %d, " ZEND_LONG_FMT " given", n_items - 1,
                                item_index);
    }
    return false;
  }
  return true;
}

// One of the two slots, and what its table holds.
struct ItemTable {
  void (*GMenuModelClass::*slot)(GMenuModel *, gint, GHashTable **);
  const char *method;  // the PHP method, a literal: subtype_vfunc() keys by its address
  const char *origin;
  GDestroyNotify free_value;
  // a full reference for `self`'s item, nullptr with a Throwable; `stored` is GMenu's own value of
  // that name or nullptr
  gpointer (*from_php)(GMenuModel *self, zval *value, gpointer stored);
  void (*to_php)(gpointer value, zval *rv);
};

// An attribute's value: whatever a GVariant can hold. PHP reads a stored one as a plain value,
// which does not say its type (an icon's `(sv)`, an int64 target): handed back unchanged, it is
// that one.
gpointer attribute_from_php(GMenuModel *, zval *value, gpointer stored) {
  if (stored != nullptr) {
    zval plain;
    variant_to_php(static_cast<GVariant *>(stored), &plain);
    const bool unchanged = zend_is_identical(&plain, value);
    zval_ptr_dtor(&plain);
    if (unchanged) return g_variant_ref(static_cast<GVariant *>(stored));
  }
  GVariant *variant = php_to_variant(value, nullptr);
  return variant != nullptr ? g_variant_ref_sink(variant) : nullptr;
}

// A link's menu.
gpointer link_from_php(GMenuModel *self, zval *value, gpointer) {
  GObject *menu = Z_TYPE_P(value) == IS_OBJECT ? unwrap(value, G_TYPE_MENU_MODEL) : nullptr;
  if (menu == nullptr && EG(exception) == nullptr) {
    zend_type_error(
        "GMenuModel::vfunc_get_item_links(): Return value must hold only GMenuModel, %s given",
        zend_zval_value_name(value));
  }
  if (menu == nullptr) return nullptr;
  g_object_ref(menu);  // `value` may be a reference, which PHP code run by the check changes
  if (!link_ends(self, G_MENU_MODEL(menu), "GMenuModel::vfunc_get_item_links")) {
    g_clear_object(&menu);
  }
  return menu;
}

const ItemTable item_attributes{
    .slot = &GMenuModelClass::get_item_attributes,
    .method = "vfunc_get_item_attributes",
    .origin = "GMenuModel::vfunc_get_item_attributes",
    .free_value = reinterpret_cast<GDestroyNotify>(g_variant_unref),
    .from_php = attribute_from_php,
    .to_php = [](gpointer value, zval *rv) { variant_to_php(static_cast<GVariant *>(value), rv); },
};
const ItemTable item_links{
    .slot = &GMenuModelClass::get_item_links,
    .method = "vfunc_get_item_links",
    .origin = "GMenuModel::vfunc_get_item_links",
    .free_value = g_object_unref,
    .from_php = link_from_php,
    .to_php = [](gpointer value, zval *rv) { wrap(static_cast<GObject *>(value), rv); },
};

// GMenu's own table of an item, nullptr for one it does not store: it indexes its item array
// without a bound.
GHashTable *stored_item_table(const ItemTable &which, GMenuModel *self, zend_long item_index) {
  const auto *native = static_cast<const GMenuModelClass *>(subtype_native_class(G_OBJECT(self)));
  GHashTable *table = nullptr;
  if (item_index >= 0 && item_index < native->get_n_items(self)) {
    (native->*which.slot)(self, static_cast<gint>(item_index), &table);
  }
  return table;
}

// The PHP answer (`name => value`) as the table GTK reads; what is wrong with it is thrown, and the
// entries before it stay. Null is "the item has none".
void fill_item_table(const ItemTable &which, GMenuModel *self, zval *answer, GHashTable *stored,
                     GHashTable *table) {
  if (Z_TYPE_P(answer) != IS_ARRAY) return;
  zend_string *name = nullptr;
  zval *value = nullptr;
  // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
  ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL_P(answer), name, value) {
    ZVAL_DEREF(value);
    if (Z_TYPE_P(value) == IS_NULL) continue;
    if (name == nullptr || zend_str_has_nul_byte(name) ||
        !valid_menu_attribute_name(ZSTR_VAL(name))) {
      zend_value_error(
          "%s(): Return value must be keyed by names of letters, digits and dashes, "
          "starting with a letter",
          which.origin);
      return;
    }
    gpointer converted = which.from_php(
        self, value, stored != nullptr ? g_hash_table_lookup(stored, ZSTR_VAL(name)) : nullptr);
    if (converted == nullptr) return;
    g_hash_table_insert(table, g_strdup(ZSTR_VAL(name)), converted);
  }
  ZEND_HASH_FOREACH_END();
}

// What the slot answers on a PHP subclass of GMenu: the override's array, else GMenu's own table -
// empty for an item GMenu does not store. GTK's menu tracker asks for every item an override of
// get_n_items() claims (issue 152).
GHashTable *answered_table(const ItemTable &which, GMenuModel *self, gint item_index) {
  zval zself;
  zend_function *fn = subtype_vfunc(G_OBJECT(self), which.method, &zself);
  if (fn == nullptr) {
    GHashTable *stored = stored_item_table(which, self, item_index);
    return stored != nullptr ? stored : g_hash_table_new(g_str_hash, g_str_equal);
  }
  const BusyRun busy_run(G_OBJECT(self),
                         which.origin);  // GTK walks the menu, as for ITERATING_VFUNCS
  GHashTable *table = g_hash_table_new_full(g_str_hash, g_str_equal, g_free, which.free_value);
  const SetAsideException set_aside = set_aside_exception();  // as the generated thunks do
  zval arg;
  ZVAL_LONG(&arg, item_index);
  zval ret;
  ZVAL_UNDEF(&ret);
  call_php([&] { zend_call_known_instance_method(fn, Z_OBJ(zself), &ret, 1, &arg); });
  if (EG(exception) == nullptr && !Z_ISUNDEF(ret)) {
    if (Z_ISREF(ret)) zend_unwrap_reference(&ret);  // a function &() returns a reference
    GHashTable *stored = stored_item_table(which, self, item_index);
    fill_item_table(which, self, &ret, stored, table);
    if (stored != nullptr) g_hash_table_unref(stored);
  }
  zval_ptr_dtor(&ret);
  zval_ptr_dtor(&zself);
  report_pending_exception(which.origin);
  put_back_exception(set_aside);
  return table;
}

// A new reference to a table with what an override of get_item_link() answers added to `table`,
// whose reference it takes. GTK asks that slot whether an item is a section and takes the section
// from the table: without it there, its menu tracker read a NULL model (SIGSEGV).
GHashTable *with_answered_links(GMenuModel *self, gint item_index, GHashTable *table) {
  zval zself;
  if (subtype_vfunc(G_OBJECT(self), "vfunc_get_item_link", &zself) == nullptr) return table;
  zval_ptr_dtor(&zself);
  if (OwnLook::at(self, LookFor::OwnLinks)) return table;  // that override's parent:: call
  const OwnLook look(self, LookFor::OwnLinks);
  GHashTable *all = g_hash_table_new_full(g_str_hash, g_str_equal, g_free, g_object_unref);
  GHashTableIter iter;
  g_hash_table_iter_init(&iter, table);  // GMenu's own table: it stays as it is
  gpointer name = nullptr;
  gpointer link = nullptr;
  while (g_hash_table_iter_next(&iter, &name, &link) == TRUE) {
    g_hash_table_insert(all, g_strdup(static_cast<const char *>(name)), g_object_ref(link));
  }
  g_hash_table_unref(table);
  // An exception that was pending (Rethrow) stops nothing: GTK was told of a section, and takes it
  // from here. One of the override's own does.
  const zend_object *pending = EG(exception);
  for (const char *shown : {G_MENU_LINK_SECTION, G_MENU_LINK_SUBMENU}) {
    link = G_MENU_MODEL_GET_CLASS(self)->get_item_link(self, item_index, shown);
    // what GTK was told of this link when the override answers otherwise now (issue 167)
    if (link == nullptr) link = answered_link(self, item_index, shown);
    if (link != nullptr) g_hash_table_insert(all, g_strdup(shown), link);
    if (EG(exception) != pending) break;
  }
  return all;
}

// The get_item_attributes slot of a PHP subclass.
void vfunc_thunk_get_item_attributes(GMenuModel *self, gint item_index, GHashTable **attributes) {
  *attributes = answered_table(item_attributes, self, item_index);
}

// The get_item_links slot of a PHP subclass.
void vfunc_thunk_get_item_links(GMenuModel *self, gint item_index, GHashTable **links) {
  *links = with_answered_links(self, item_index, answered_table(item_links, self, item_index));
}

// Installer, also run for an override of get_n_items() (VFUNC_INSTALLED_WITH in
// gen/gir/config.php).
void vfunc_install_get_item_attributes(gpointer klass) {
  G_MENU_MODEL_CLASS(klass)->get_item_attributes = vfunc_thunk_get_item_attributes;
}

// The same for the links, and for an override of get_item_link().
void vfunc_install_get_item_links(gpointer klass) {
  G_MENU_MODEL_CLASS(klass)->get_item_links = vfunc_thunk_get_item_links;
}

// parent::vfunc_get_item_attributes() / _links(): GMenu's own table of an item it stores.
void native_item_table(const ItemTable &which, zval *zself, zend_long item_index, zval *rv) {
  GObject *object = unwrap(zself, G_TYPE_MENU_MODEL);
  if (object == nullptr) return;
  if (!is_php_type(G_OBJECT_TYPE(object))) {
    zend_throw_exception_ex(spl_ce_LogicException, 0,
                            "%s(): for parent:: chaining from a PHP subclass only; call "
                            "get_item_attribute_value() or get_item_link() instead",
                            which.origin);
    return;
  }
  GMenuModel *self = G_MENU_MODEL(object);
  GHashTable *table = stored_item_table(which, self, item_index);
  if (table == nullptr) {
    zend_argument_value_error(
        1, "must be the position of an item the menu stores (parent::vfunc_get_n_items())");
    return;
  }
  array_init(rv);
  GHashTableIter iter;
  g_hash_table_iter_init(&iter, table);
  gpointer name = nullptr;
  gpointer value = nullptr;
  while (g_hash_table_iter_next(&iter, &name, &value) == TRUE) {
    zval entry;
    which.to_php(value, &entry);
    add_assoc_zval(rv, static_cast<const char *>(name), &entry);
  }
  g_hash_table_unref(table);
}

}  // namespace
