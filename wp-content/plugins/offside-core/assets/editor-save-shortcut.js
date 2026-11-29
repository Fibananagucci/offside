(function (root) {
    'use strict';
    // The editor owns this binding; nothing is installed on other admin/frontend pages.
    root.offsideBindSaveShortcut = function (doc, save) {
        const view = doc.defaultView;
        const frames = new Map();
        function detach(entry) {
            try { if (entry.window) { entry.window.removeEventListener('keydown', key, true); } }
            catch (error) { /* A navigated WindowProxy may now be cross-origin. Its old listeners are gone. */ }
        }
        function key(event) {
            const isSave = event.code === 'KeyS' || (event.key || '').toLowerCase() === 's' || event.keyCode === 83;
            if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey || !isSave) { return; }
            event.preventDefault();
            event.stopPropagation();
            if (!event.repeat) { save(); }
        }
        function bindFrame(frame, entry) {
            let current;
            try { current = frame.contentDocument; } catch (error) { /* Never access a cross-origin canvas. */ }
            if (entry.document === current) { return; }
            detach(entry);
            entry.document = current;
            entry.window = current && current.defaultView;
            if (entry.window) { entry.window.addEventListener('keydown', key, true); }
        }
        function scan() {
            const current = new Set(doc.querySelectorAll('iframe[name="editor-canvas"]'));
            frames.forEach((entry, frame) => {
                if (!current.has(frame)) {
                    frame.removeEventListener('load', entry.load);
                    detach(entry);
                    frames.delete(frame);
                }
            });
            current.forEach((frame) => {
                if (!frames.has(frame)) {
                    const entry = {document: null, window: null};
                    entry.load = () => bindFrame(frame, entry);
                    frames.set(frame, entry);
                    frame.addEventListener('load', entry.load);
                }
                bindFrame(frame, frames.get(frame));
            });
        }
        // Capture in each owning Window, before block/React handlers and browser defaults.
        view.addEventListener('keydown', key, true);
        view.addEventListener('focus', scan, true);
        doc.addEventListener('focusin', scan, true);
        const observer = new view.MutationObserver(scan);
        observer.observe(doc.documentElement, {childList: true, subtree: true, attributes: true, attributeFilter: ['src', 'name']});
        scan();
        return function () {
            observer.disconnect();
            view.removeEventListener('keydown', key, true);
            view.removeEventListener('focus', scan, true);
            doc.removeEventListener('focusin', scan, true);
            frames.forEach((entry, frame) => {
                frame.removeEventListener('load', entry.load);
                detach(entry);
            });
            frames.clear();
        };
    };
})(window);
