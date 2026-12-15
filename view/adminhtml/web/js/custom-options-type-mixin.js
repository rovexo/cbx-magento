define(
    [
    'uiRegistry'
    ], function (registry) {
        'use strict';

        /**
         * Index of the container CustomOptionsPlugin injects next to `container_common`.
         */
        const CB_INDEX = 'container_config_box';

        /**
         * Core's updateComponents() resolves each index through `filterPlaceholder`, which
         * queries by `parentScope`. That only finds components sitting beside the type select
         * inside `container_common`; containers one level up — core's own
         * `container_type_static` and `values`, and ours — have to be queried by `dataScope`
         * instead. Core hard-codes those two in a switch and offers no seam for a third-party
         * index, so rather than re-implement the whole method (which silently drifts every
         * time Adobe touches it) we hide our index from core's loop and toggle it ourselves.
         */
        const mixin = {

            /**
             * Show, hide or clear components based on the current type value.
             *
             * @param {String} currentValue
             * @param {Boolean} isInitialization
             * @returns {Element}
             */
            updateComponents: function (currentValue, isInitialization) {
                const groups = this.indexesMap[CB_INDEX],
                    currentGroup = this.valuesMap[currentValue],
                    changed = currentGroup !== this.previousGroup;

                if (!groups) {
                    return this._super(currentValue, isInitialization);
                }

                // Core would build a parentScope-based query for this index and never resolve
                // it, so keep it out of the loop and restore it right after.
                delete this.indexesMap[CB_INDEX];
                this._super(currentValue, isInitialization);
                this.indexesMap[CB_INDEX] = groups;

                if (changed) {
                    this.toggleByDataScope(
                        CB_INDEX,
                        groups.indexOf(currentGroup) !== -1,
                        isInitialization
                    );
                }

                return this;
            },

            /**
             * Toggle a component that lives outside the type select's parentScope.
             *
             * @param {String} index
             * @param {Boolean} visible
             * @param {Boolean} isInitialization
             * @returns {Element}
             */
            toggleByDataScope: function (index, visible, isInitialization) {
                const query = 'ns=' + this.ns +
                    ', dataScope=' + this.parentScope +
                    ', index=' + index;

                if (isInitialization) {
                    registry.async(query)(function (component) {
                        component.visible(visible);
                    });
                } else {
                    const component = registry.get(query);

                    if (component) {
                        component.visible(visible);
                    }
                }

                return this;
            }
        };

        return function (target) {
            return target.extend(mixin);
        };
    }
);
