<script>

window['__name__'] = function() {
    const viewportUid = '__VIEWPORT_UID__';
    const viewportObject = objects[viewportUid];
    if (!viewportObject || !viewportObject.attributes) {
        return;
    }

    const attrs = viewportObject.attributes;
    const childUids = Array.isArray(attrs.scroll_child_uids) ? attrs.scroll_child_uids : [];
    const basePointsMap = (attrs.scroll_base_points && typeof attrs.scroll_base_points === 'object') ? attrs.scroll_base_points : {};
    const initialRenderables = (attrs.scroll_initial_renderables && typeof attrs.scroll_initial_renderables === 'object') ? attrs.scroll_initial_renderables : {};
    if (childUids.length === 0) {
        return;
    }

    function toPixiColor(value, fallback) {
        if (value === null || value === undefined) return fallback;
        if (typeof value === 'number' && Number.isFinite(value)) return value;
        if (typeof value === 'string') {
            const trimmed = value.trim();
            if (trimmed.startsWith('#')) {
                const parsed = parseInt(trimmed.slice(1), 16);
                return Number.isFinite(parsed) ? parsed : fallback;
            }
            if (/^0x[0-9a-f]+$/i.test(trimmed)) {
                const parsed = parseInt(trimmed, 16);
                return Number.isFinite(parsed) ? parsed : fallback;
            }
            if (/^[0-9a-f]{6}$/i.test(trimmed)) {
                const parsed = parseInt(trimmed, 16);
                return Number.isFinite(parsed) ? parsed : fallback;
            }
        }
        return fallback;
    }

    function getPointerPosition(e) {
        if (e && typeof e.clientX === 'number' && typeof e.clientY === 'number') {
            return { x: e.clientX, y: e.clientY };
        }
        if (e && e.data && e.data.originalEvent && typeof e.data.originalEvent.clientX === 'number' && typeof e.data.originalEvent.clientY === 'number') {
            return { x: e.data.originalEvent.clientX, y: e.data.originalEvent.clientY };
        }
        if (e && e.data && e.data.global && typeof e.data.global.x === 'number' && typeof e.data.global.y === 'number') {
            return { x: e.data.global.x, y: e.data.global.y };
        }
        return { x: 0, y: 0 };
    }

    const startPointer = getPointerPosition(typeof event !== 'undefined' ? event : null);
    // Posizione locale al viewport (PIXI) del pointerdown: robusta ai transform,
    // usata per distinguere click da drag e mappare la cella cliccata.
    let startLocal = null;
    if (typeof event !== 'undefined' && event && event.data && typeof event.data.getLocalPosition === 'function' && shape) {
        try {
            const lp = event.data.getLocalPosition(shape);
            startLocal = { x: lp.x, y: lp.y };
        } catch (e) { startLocal = null; }
    }

    // Bounds del viewport: preferisce la posizione reale dello shape
    // (gli attributi PHP possono essere in coordinate relative al contenitore).
    let vpLeft = attrs.scroll_viewport_left;
    let vpTop = attrs.scroll_viewport_top;
    let vpRight = attrs.scroll_viewport_right;
    let vpBottom = attrs.scroll_viewport_bottom;
    const vpShape = shapes[viewportUid];
    if (vpShape && typeof vpShape.x === 'number' && typeof vpShape.y === 'number') {
        const w = (typeof vpShape.width === 'number' && vpShape.width > 0) ? vpShape.width : ((attrs.scroll_viewport_right || 0) - (attrs.scroll_viewport_left || 0));
        const h = (typeof vpShape.height === 'number' && vpShape.height > 0) ? vpShape.height : ((attrs.scroll_viewport_bottom || 0) - (attrs.scroll_viewport_top || 0));
        vpLeft = vpShape.x;
        vpTop = vpShape.y;
        vpRight = vpShape.x + w;
        vpBottom = vpShape.y + h;
    }

    // Clip: maschera = rettangolo del viewport; tutto ciò che esce sparisce.
    // La maschera e' in coordinate assolute (come i figli).
    const maskLayer = (typeof mainLayer !== 'undefined' && mainLayer)
        ? mainLayer
        : ((typeof app !== 'undefined' && app && app.stage) ? app.stage : null);
    let clipMask = null;
    if (typeof PIXI !== 'undefined' && maskLayer) {
        clipMask = new PIXI.Graphics();
        clipMask.beginFill(0xffffff);
        clipMask.drawRect(vpLeft, vpTop, vpRight - vpLeft, vpBottom - vpTop);
        clipMask.endFill();
        clipMask.renderable = false;
        maskLayer.addChild(clipMask);
        // Traccia la maschera per pulirla quando il viewport viene distrutto
        window['__viewport_scroll_clip_' + viewportUid] = clipMask;
    }
    function applyClipMasks() {
        if (!clipMask || clipMask.destroyed) return;
        childUids.forEach(function(uid) {
            const s = shapes[uid];
            if (s && !s.destroyed && s.mask !== clipMask) {
                s.mask = clipMask;
            }
        });
    }
    applyClipMasks();
    // Gli sprite caricano async: riprova per agganciare la maschera
    setTimeout(applyClipMasks, 300);
    setTimeout(applyClipMasks, 1000);
    setTimeout(applyClipMasks, 3000);

    const currentBaseX = {};
    const currentBaseY = {};
    const currentBasePoints = {};
    let currentContentLeft = null;
    let currentContentRight = null;
    let currentContentTop = null;
    let currentContentBottom = null;
    childUids.forEach(function(uid) {
        const obj = objects[uid];
        const isMultiLine = obj && (obj.type === 'multi_line' || obj.type === 'line') && Array.isArray(basePointsMap[uid]) && basePointsMap[uid].length > 0;
        const isPanelItem = typeof uid === 'string' && uid.indexOf('_container_panel') !== -1;
        const initiallyVisible = initialRenderables[uid] === undefined ? true : !!initialRenderables[uid];
        const currentlyVisible = !!(obj && obj.attributes && obj.attributes.renderable);
        const includeInBounds = !isPanelItem || initiallyVisible || currentlyVisible;

        if (objects[uid] && typeof objects[uid].x === 'number' && typeof objects[uid].y === 'number') {
            currentBaseX[uid] = objects[uid].x;
            currentBaseY[uid] = objects[uid].y;
        } else {
            currentBaseX[uid] = (attrs.scroll_base_positions_x && typeof attrs.scroll_base_positions_x[uid] === 'number')
                ? attrs.scroll_base_positions_x[uid]
                : 0;
            currentBaseY[uid] = (attrs.scroll_base_positions_y && typeof attrs.scroll_base_positions_y[uid] === 'number')
                ? attrs.scroll_base_positions_y[uid]
                : 0;
        }

        let left = currentBaseX[uid];
        let right = currentBaseX[uid];
        let top = currentBaseY[uid];
        let bottom = currentBaseY[uid];

        if (isMultiLine) {
            const sourcePoints = (obj && Array.isArray(obj.points) && obj.points.length > 0)
                ? obj.points
                : basePointsMap[uid];
            currentBasePoints[uid] = sourcePoints.map(function(p) {
                return { x: Number(p.x) || 0, y: Number(p.y) || 0 };
            });

            const xs = currentBasePoints[uid].map(function(p) { return p.x; });
            const ys = currentBasePoints[uid].map(function(p) { return p.y; });
            left = Math.min.apply(null, xs);
            right = Math.max.apply(null, xs);
            top = Math.min.apply(null, ys);
            bottom = Math.max.apply(null, ys);
            currentBaseX[uid] = left;
            currentBaseY[uid] = top;
        } else {
            const itemW = (attrs.scroll_item_widths && typeof attrs.scroll_item_widths[uid] === 'number') ? attrs.scroll_item_widths[uid] : 1;
            const itemH = (attrs.scroll_item_heights && typeof attrs.scroll_item_heights[uid] === 'number') ? attrs.scroll_item_heights[uid] : 1;
            right = currentBaseX[uid] + itemW;
            bottom = currentBaseY[uid] + itemH;
        }

        if (includeInBounds) {
            currentContentLeft = currentContentLeft === null ? left : Math.min(currentContentLeft, left);
            currentContentRight = currentContentRight === null ? right : Math.max(currentContentRight, right);
            currentContentTop = currentContentTop === null ? top : Math.min(currentContentTop, top);
            currentContentBottom = currentContentBottom === null ? bottom : Math.max(currentContentBottom, bottom);
        }
    });

    const state = {
        startPointerX: startPointer.x,
        startPointerY: startPointer.y,
        basePositionsX: currentBaseX,
        basePositionsY: currentBaseY,
        itemWidths: attrs.scroll_item_widths || {},
        itemHeights: attrs.scroll_item_heights || {},
        basePoints: currentBasePoints,
        viewportLeft: vpLeft,
        viewportRight: vpRight,
        viewportTop: vpTop,
        viewportBottom: vpBottom,
        contentLeft: currentContentLeft !== null ? currentContentLeft : attrs.scroll_content_left,
        contentRight: currentContentRight !== null ? currentContentRight : attrs.scroll_content_right,
        contentTop: currentContentTop !== null ? currentContentTop : attrs.scroll_content_top,
        contentBottom: currentContentBottom !== null ? currentContentBottom : attrs.scroll_content_bottom
    };

    function moveItems(deltaX, deltaY) {
        const contentSpanX = state.contentRight - state.contentLeft;
        const viewportSpanX = state.viewportRight - state.viewportLeft;
        const contentSpan = state.contentBottom - state.contentTop;
        const viewportSpan = state.viewportBottom - state.viewportTop;
        let appliedDeltaX = deltaX;
        let appliedDeltaY = deltaY;

        if (contentSpanX > viewportSpanX) {
            const minDeltaX = state.viewportRight - state.contentRight;
            const maxDeltaX = state.viewportLeft - state.contentLeft;
            appliedDeltaX = Math.max(minDeltaX, Math.min(maxDeltaX, deltaX));
        }

        if (contentSpan > viewportSpan) {
            const minDeltaY = state.viewportBottom - state.contentBottom;
            const maxDeltaY = state.viewportTop - state.contentTop;
            appliedDeltaY = Math.max(minDeltaY, Math.min(maxDeltaY, deltaY));
        }

        childUids.forEach(function(uid) {
            const baseX = state.basePositionsX[uid];
            const baseY = state.basePositionsY[uid];
            const obj = objects[uid];
            const isMultiLine = obj && (obj.type === 'multi_line' || obj.type === 'line') && Array.isArray(basePointsMap[uid]) && basePointsMap[uid].length > 0;
            const isPanelItem = typeof uid === 'string' && uid.indexOf('_container_panel') !== -1;
            const intendedVisible = !!(obj && obj.attributes && obj.attributes.renderable);
            if (typeof baseX !== 'number' || typeof baseY !== 'number') {
                return;
            }

            const newX = baseX + appliedDeltaX;
            const newY = baseY + appliedDeltaY;

            let left = newX;
            let right = newX;
            let top = newY;
            let bottom = newY;

            if (isMultiLine) {
                const basePoints = Array.isArray(state.basePoints[uid]) && state.basePoints[uid].length > 0
                    ? state.basePoints[uid]
                    : basePointsMap[uid];
                const translatedPoints = basePoints.map(function(p) {
                    return {
                        x: (Number(p.x) || 0) + appliedDeltaX,
                        y: (Number(p.y) || 0) + appliedDeltaY
                    };
                });

                const xs = translatedPoints.map(function(p) { return p.x; });
                const ys = translatedPoints.map(function(p) { return p.y; });
                left = Math.min.apply(null, xs);
                right = Math.max.apply(null, xs);
                top = Math.min.apply(null, ys);
                bottom = Math.max.apply(null, ys);

                if (shapes[uid] && typeof shapes[uid].clear === 'function') {
                    const lineThickness = (obj && typeof obj.thickness === 'number') ? obj.thickness : 1;
                    const lineColor = toPixiColor((obj && obj.color !== undefined && obj.color !== null) ? obj.color : null, 0x000000);
                    shapes[uid].clear();
                    shapes[uid].lineStyle(lineThickness, lineColor);
                    if (translatedPoints.length > 0) {
                        shapes[uid].moveTo(translatedPoints[0].x, translatedPoints[0].y);
                        for (let i = 1; i < translatedPoints.length; i++) {
                            shapes[uid].lineTo(translatedPoints[i].x, translatedPoints[i].y);
                        }
                    }
                }

                if (obj) {
                    obj.points = translatedPoints;
                    obj.x = left;
                    obj.y = top;
                }
            } else {
                const fallbackWidth = (typeof state.itemWidths[uid] === 'number') ? state.itemWidths[uid] : 1;
                const fallbackHeight = (typeof state.itemHeights[uid] === 'number') ? state.itemHeights[uid] : 1;
                const shapeWidth = (shapes[uid] && typeof shapes[uid].width === 'number' && shapes[uid].width > 0) ? shapes[uid].width : fallbackWidth;
                const shapeHeight = (shapes[uid] && typeof shapes[uid].height === 'number' && shapes[uid].height > 0) ? shapes[uid].height : fallbackHeight;
                right = newX + shapeWidth;
                bottom = newY + shapeHeight;

                if (shapes[uid]) {
                    shapes[uid].x = newX;
                    shapes[uid].y = newY;
                }

                if (obj) {
                    obj.x = newX;
                    obj.y = newY;
                }
            }

            const intersectsX = right > state.viewportLeft && left < state.viewportRight;
            const intersectsY = bottom > state.viewportTop && top < state.viewportBottom;
            const isVisible = intersectsX && intersectsY;

            if (shapes[uid]) {
                shapes[uid].renderable = isPanelItem ? (intendedVisible && isVisible) : isVisible;
            }

            if (obj && obj.attributes && !isPanelItem) {
                obj.attributes.renderable = isVisible;
            }
        });
    }

    const moveHandlerName = '__viewport_scroll_move_' + viewportUid;
    const upHandlerName = '__viewport_scroll_up_' + viewportUid;
    window['__viewport_scroll_drag_' + viewportUid] = state;
    window.__disableGlobalPan = true;

    window[moveHandlerName] = function(e) {
        const dragState = window['__viewport_scroll_drag_' + viewportUid];
        if (!dragState) {
            return;
        }

        const pointer = getPointerPosition(e);
        const pointerX = pointer.x;
        const pointerY = pointer.y;

        const deltaX = pointerX - dragState.startPointerX;
        const deltaY = pointerY - dragState.startPointerY;
        moveItems(deltaX, deltaY);
    };

    window[upHandlerName] = function(e) {
        window.removeEventListener('pointermove', window[moveHandlerName]);
        window.removeEventListener('pointerup', window[upHandlerName]);
        window.removeEventListener('pointercancel', window[upHandlerName]);
        window.removeEventListener('mouseup', window[upHandlerName]);
        window.removeEventListener('blur', window[upHandlerName]);
        window['__viewport_scroll_drag_' + viewportUid] = null;
        window.__disableGlobalPan = false;
    };

    window.addEventListener('pointermove', window[moveHandlerName]);
    window.addEventListener('pointerup', window[upHandlerName]);
    window.addEventListener('pointercancel', window[upHandlerName]);
    window.addEventListener('mouseup', window[upHandlerName]);
    window.addEventListener('blur', window[upHandlerName]);
};

window['__name__']();

</script>
