-- Shared fitting choices for Custom Orders, Orders and Product Builder.
-- Keep the existing jm-* values so saved items and rate cards remain compatible.
-- Safe to run again; the unique spec/department/type/value key prevents duplicates.
INSERT INTO product_spec_options
  (spec_key, department, field_type, field_label, color, label, value,
   sort_order, field_sort_order, active, apply_to_subcategories)
VALUES
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'Category 1',   'jm-1',   10, 10, 1, 0),
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'Category 2',   'jm-2',   20, 10, 1, 0),
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'Category 3',   'jm-3',   30, 10, 1, 0),
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'Category 3-A', 'jm-3-a', 40, 10, 1, 0),
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'Category 3-B', 'jm-3-b', 50, 10, 1, 0),
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'Category 3-C', 'jm-3-c', 60, 10, 1, 0),
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'TFP',          'tfp',    70, 10, 1, 0),
  ('fitting', 'F', 'dropdown', 'Fitting', 'fitting', 'Parts',        'parts',  80, 10, 1, 0)
ON DUPLICATE KEY UPDATE
  label = VALUES(label),
  sort_order = VALUES(sort_order),
  active = VALUES(active);
