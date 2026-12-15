{
    undoStack: [], redoStack: [], known: {}, applying: false, active: '', hidden: [], focusMode: false, message: '', initialState: '', busy: false,
    init() { this.initialState=JSON.stringify(this.$wire.batchRows); },
    dirty() { return this.$root.isConnected && this.$wire.batchIds.length>0 && (JSON.stringify(this.$wire.batchRows)!==this.initialState || this.$wire.batchIds.some(id=>String(id).startsWith('new-'))); },
    guardUnload(e) { if(this.dirty()) {e.preventDefault(); e.returnValue='';} },
    guardNavigate(e) { if(this.dirty() && !window.confirm('Perubahan anggaran belum disimpan. Tinggalkan halaman?')) e.preventDefault(); },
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
    number(value,scale=2) {
        let v=String(value??'').trim();
        if (!v) return '';
        if (v.length>32) return null;
        const plain=new RegExp('^\\d{1,15}(?:\\.\\d{1,'+scale+'})?$');
        const indonesia=new RegExp('^(?:\\d+|\\d{1,3}(?:\\.\\d{3})+),\\d{1,'+scale+'}$');
        if (indonesia.test(v)) v=v.replace(/\./g,'').replace(',','.');
        else if (!plain.test(v) && /^\d{1,3}(?:\.\d{3})+$/.test(v)) v=v.replace(/\./g,'');
        return plain.test(v)?v:null;
    },
    cellValue(el,value) {
        if (!el || el.disabled) return null;
        const scale=el.dataset.sheetScale;
        return scale ? this.number(value,Number(scale)) : value;
    },
    validCell(el,value) {
        return el && !el.disabled && value!==null && (el.tagName==='SELECT' || el.maxLength<0 || value.length<=el.maxLength) &&
            (el.tagName!=='SELECT' || Array.from(el.options).some(o=>o.value===value));
    },
    apply(changes) {
        this.applying=true;
        try { changes.forEach(c=>{const el=this.lookup(c.key); if(el && !el.disabled) this.setCell(el,c.after);}); }
        finally { this.applying=false; }
    },
    editBlock(targets) {
        targets=targets.map(t=>({el:t.el,value:this.cellValue(t.el,t.value)}));
        if (targets.some(t=>!this.validCell(t.el,t.value))) {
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
    async paste(e) {
        if (!e.target.dataset.sheetCell || !e.clipboardData) return;
        const text=e.clipboardData.getData('text/plain');
        if (!/[\t\r\n]/.test(text)) return;
        e.preventDefault();
        if (this.busy) return;
        if (text.length>100000) { this.message='Blok Excel terlalu besar.'; return; }
        const grid=text.replace(/(?:\r\n|\r|\n)$/,'').split(/\r\n|\r|\n/).map(line=>line.split('\t'));
        if (!grid.length || grid.some(row=>row.length!==grid[0].length || row.some(v=>v.startsWith(String.fromCharCode(34))))) {
            this.message='Gunakan blok persegi tanpa header atau sel multiline. Tidak ada sel diubah.'; return;
        }
        const rows=this.matrix(), r=rows.findIndex(row=>row.includes(e.target));
        if (r<0) return;
        const c=rows[r].indexOf(e.target);
        const missing=Math.max(0,r+grid.length-rows.length);
        const prototype=rows[rows.length-1];
        // Preflight every target, including the columns of rows that would be appended.
        if (grid.some((row,i)=>row.some((v,j)=>{
            const el=(rows[r+i]??prototype)?.[c+j];
            return !this.validCell(el,this.cellValue(el,v));
        }))) {
            this.message='Blok tidak sesuai kolom atau nominal tidak valid. Tidak ada sel diubah.'; return;
        }
        if (missing && (!this.$wire.sheetMode || rows.length+missing>100)) {
            this.message='Blok melebihi batas sesi edit. Tidak ada sel diubah.'; return;
        }
        if (missing) {
            const reference=prototype[0].dataset.sheetCell.split('.')[0];
            this.busy=true;
            try {
                const ok=await this.$wire.extendSheet(reference,missing);
                await this.$nextTick();
                await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
                if (!ok || this.matrix().length!==rows.length+missing) {
                    this.message='Baris tambahan belum tersedia. Periksa pesan validasi.'; return;
                }
            } catch (_) {
                this.message='Tidak dapat menambah baris. Periksa pesan validasi.'; return;
            } finally { this.busy=false; }
        }
        const current=this.matrix();
        const targets=grid.flatMap((row,i)=>row.map((value,j)=>({el:current[r+i]?.[c+j],value})));
        this.editBlock(targets);
        if (missing) this.message=missing+' baris baru ditambahkan. Periksa sebelum menyimpan.';
    },
    scaled(value,scale=2) {
        const v=this.number(value,scale);
        if (v===null || v==='') return null;
        const [whole,fraction='']=v.split('.');
        return BigInt(whole)*(10n**BigInt(scale))+BigInt(fraction.padEnd(scale,'0'));
    },
    monthly(values) {
        let cents=0n, any=false;
        for (const value of Object.values(values||{})) {
            if (!String(value??'').trim()) continue;
            const amount=this.scaled(value);
            if (amount===null) return {valid:false,any:true,cents:0n};
            cents+=amount; any=true;
        }
        return {valid:cents<=99999999999999999n,any,cents};
    },
    money(cents) {
        return (cents/100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g,'.')+','+(cents%100n).toString().padStart(2,'0');
    },
    rowAmount(row) {
        const f=row?.fields||{}, monthly=this.monthly(row?.months);
        if (!monthly.valid) return null;
        let total;
        if (f.lineCalculationMode==='quantity_price') {
            const q=this.scaled(f.lineQuantity,4), p=this.scaled(f.lineUnitPrice,4);
            if (q===null || p===null) return null;
            total=(q*p+500000n)/1000000n;
            if (monthly.any && total!==monthly.cents) return null;
        } else total=monthly.any?monthly.cents:this.scaled(f.lineAmount);
        return total!==null && total<=99999999999999999n?total:null;
    },
    rowTotal(row) {
        const amount=this.rowAmount(row);
        return amount===null?'Periksa isian':this.money(amount);
    },
    groupTotals() {
        const groups=new Map();
        const labels=JSON.parse(this.$root.dataset.sheetUnits||'{}');
        for (const id of this.$wire.batchIds) {
            const row=this.$wire.batchRows[id], s=this.$wire.batchSnapshots[id];
            if (!row || !s) continue;
            const f=row.fields||{}, group=String(f.lineGroup||'').trim(), subgroup=String(f.lineSubgroup||'').trim();
            const parts=subgroup.split(' / ');
            const path=[...(group?[group]:[]),...(subgroup?(parts.some(p=>!p.trim())?[subgroup]:parts):[])];
            const amount=this.rowAmount(row);
            for (let depth=0;depth<=path.length;depth++) {
                const prefix=path.slice(0,depth), key=JSON.stringify([s.unit,s.category,...prefix]);
                const g=groups.get(key)??{key,label:(labels[String(s.unit)]??'Tanpa unit')+' · '+s.category+(depth?' / '+prefix.join(' / '):''),depth,count:0,valid:true,cents:0n};
                g.count++;
                if (amount===null) g.valid=false; else g.cents+=amount;
                groups.set(key,g);
            }
        }
        return Array.from(groups.values()).map(g=>({...g,total:g.valid?this.money(g.cents):'Periksa isian'}));
    },
    monthTotal(values) {
        const m=this.monthly(values);
        return !m.valid?'Periksa nominal':m.any?this.money(m.cents):'—';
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
