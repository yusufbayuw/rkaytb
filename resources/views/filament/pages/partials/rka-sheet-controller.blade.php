{
    undoStack: [], redoStack: [], known: {}, applying: false, active: '', hidden: [], focusMode: false, message: '',
    cells() { return Array.from(this.$root.querySelectorAll('[data-sheet-cell]')).filter(e => !e.disabled && e.getClientRects().length); },
    matrix() {
        return Array.from(this.$root.querySelectorAll('tbody tr[data-sheet-row]')).map(row =>
            Array.from(row.querySelectorAll('[data-sheet-cell]')).filter(e => !e.disabled && e.getClientRects().length));
    },
    lookup(key) { return Array.from(this.$root.querySelectorAll('[data-sheet-cell]')).find(e => e.dataset.sheetCell === key); },
    focusCell(e) {
        if (!e) return;
        e.focus({preventScroll:true});
        e.scrollIntoView({block:'nearest',inline:'nearest'});
        if (e.tagName === 'INPUT') e.select();
    },
    onFocus(e) {
        const el=e.target;
        if (!el.dataset.sheetCell) return;
        this.active=el.dataset.sheetCell;
        this.known[this.active]=el.value;
    },
    record(changes) {
        if (!changes.length) return;
        this.undoStack.push(changes);
        if (this.undoStack.length>100) this.undoStack.shift();
        this.redoStack=[];
        this.message='';
    },
    onEdit(e) {
        const el=e.target, key=el.dataset.sheetCell;
        if (!key || this.applying) return;
        const before=this.known[key];
        if (before !== undefined && before !== el.value) this.record([{key,before,after:el.value}]);
        this.known[key]=el.value;
    },
    setCell(el,value) {
        el.value=value;
        el.dispatchEvent(new Event('input',{bubbles:true}));
        el.dispatchEvent(new Event('change',{bubbles:true}));
        this.known[el.dataset.sheetCell]=el.value;
    },
    validCell(el,value) {
        return (el.tagName==='SELECT' || el.maxLength<0 || value.length<=el.maxLength) &&
            (el.tagName!=='SELECT' || Array.from(el.options).some(o=>o.value===value));
    },
    apply(changes) {
        this.applying=true;
        try { changes.forEach(c=>{const el=this.lookup(c.key); if(el && !el.disabled) this.setCell(el,c.after);}); }
        finally { this.applying=false; }
    },
    editBlock(targets) {
        if (targets.some(t=>!t.el || t.el.disabled || !this.validCell(t.el,t.value))) {
            this.message='Blok tidak sesuai kolom atau melebihi batas isian. Tidak ada sel diubah.'; return;
        }
        const changes=targets.map(t=>({key:t.el.dataset.sheetCell,before:t.el.value,after:t.value})).filter(c=>c.before!==c.after);
        this.apply(changes);
        this.record(changes);
    },
    undo() {
        const changes=this.undoStack.pop();
        if (!changes) return;
        this.apply(changes.map(c=>({key:c.key,after:c.before})));
        this.redoStack.push(changes); this.message='Perubahan sel dibatalkan.';
    },
    redo() {
        const changes=this.redoStack.pop();
        if (!changes) return;
        this.apply(changes); this.undoStack.push(changes); this.message='Perubahan sel diterapkan kembali.';
    },
    clearHistory() { this.undoStack=[]; this.redoStack=[]; this.known={}; this.message=''; },
    move(e) {
        const el=e.target;
        if (!el.dataset.sheetCell) return;
        if ((e.ctrlKey || e.metaKey) && !e.altKey) {
            if (e.key.toLowerCase()==='z') { e.preventDefault(); e.shiftKey?this.redo():this.undo(); }
            else if (e.key.toLowerCase()==='y') { e.preventDefault(); this.redo(); }
            return;
        }
        if (e.altKey || e.isComposing) return;
        const rows=this.matrix(), r=rows.findIndex(row=>row.includes(el));
        if (r<0) return;
        const c=rows[r].indexOf(el);
        let target;
        if (e.key==='Enter' && el.tagName==='INPUT') target=rows[r+(e.shiftKey?-1:1)]?.[c];
        else if (e.key==='ArrowDown' && el.tagName==='INPUT') target=rows[r+1]?.[c];
        else if (e.key==='ArrowUp' && el.tagName==='INPUT') target=rows[r-1]?.[c];
        else if (e.key==='ArrowLeft' && el.tagName==='INPUT' && el.selectionStart===0 && el.selectionEnd===0) target=rows[r][c-1];
        else if (e.key==='ArrowRight' && el.tagName==='INPUT' && el.selectionStart===el.value.length && el.selectionEnd===el.value.length) target=rows[r][c+1];
        else if (e.key==='Tab') {
            const cells=this.cells(), i=cells.indexOf(el);
            target=cells[i+(e.shiftKey?-1:1)];
        }
        if (target) { e.preventDefault(); this.focusCell(target); }
    },
    paste(e) {
        if (!e.target.dataset.sheetCell || !e.clipboardData) return;
        const text=e.clipboardData.getData('text/plain');
        if (!/[\t\r\n]/.test(text)) return;
        e.preventDefault();
        if (text.length>100000) { this.message='Blok Excel terlalu besar.'; return; }
        const grid=text.replace(/(?:\r\n|\r|\n)$/,'').split(/\r\n|\r|\n/).map(line=>line.split('\t'));
        if (!grid.length || grid.some(row=>row.length!==grid[0].length || row.some(v=>v.startsWith(String.fromCharCode(34))))) {
            this.message='Gunakan blok persegi tanpa header atau sel multiline. Tidak ada sel diubah.'; return;
        }
        const rows=this.matrix(), r=rows.findIndex(row=>row.includes(e.target));
        if (r<0) return;
        const c=rows[r].indexOf(e.target);
        const targets=grid.flatMap((row,i)=>row.map((value,j)=>({el:rows[r+i]?.[c+j],value})));
        this.editBlock(targets);
    },
    monthTotal(values) {
        let cents=0n, any=false;
        for (const value of Object.values(values||{})) {
            const v=String(value??'').trim();
            if (!v) continue;
            if (!/^\d{1,15}(?:\.\d{1,2})?$/.test(v)) return 'Periksa nominal';
            const [whole,fraction='']=v.split('.');
            cents+=BigInt(whole)*100n+BigInt(fraction.padEnd(2,'0'));
            any=true;
        }
        if (!any) return '—';
        if (cents>99999999999999999n) return 'Di luar batas';
        return (cents/100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g,'.')+','+(cents%100n).toString().padStart(2,'0');
    },
    fillRight() {
        const source=this.lookup(this.active);
        if (!source || source.disabled || !source.dataset.sheetMonth || !source.getClientRects().length) {
            this.message='Pilih sel bulan terlebih dahulu.'; return;
        }
        const row=Array.from(source.closest('tr').querySelectorAll('[data-sheet-month]')).filter(el=>!el.disabled && el.getClientRects().length);
        const targets=row.slice(row.indexOf(source)+1).map(el=>({el,value:source.value}));
        this.editBlock(targets);
    }
}
