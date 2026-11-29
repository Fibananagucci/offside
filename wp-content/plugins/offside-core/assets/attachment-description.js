(() => {
    const details = window.wp?.media?.view?.Attachment?.Details;
    if (!details) return;

    for (const view of [details, details.TwoColumn].filter(Boolean)) {
        const template = view.prototype.template;
        view.prototype.template = function (data) {
            if (data.offsideDescriptionOnly) {
                data = { ...data, allowLocalEdits: false, can: { ...data.can, save: false } };
            }
            return template.call(this, data);
        };
    }

    const render = details.prototype.render;
    details.prototype.render = function () {
        const view = render.apply(this, arguments);
        const description = this.el.querySelector('[data-setting="description"] textarea');
        if (description && this.model.get('offsideDescriptionOnly')) description.readOnly = false;
        return view;
    };
})();
