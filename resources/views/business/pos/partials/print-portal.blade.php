{{--
    Printing exactly one slip, and nothing else.

    Hiding the rest of the page with CSS is the usual trick and it is the reason
    bills came out as several identical pages: the slip sits inside a
    full-screen flex layout — and, after a sale, inside a fixed overlay — and a
    fixed ancestor is painted onto every page the browser makes, while hidden
    siblings still take up room and push out blanks.

    So the slip is moved, for the moment of printing, to a container that is a
    direct child of <body> with nothing around it. Every other child of body is
    hidden outright. Afterwards it goes back where it was, so the screen is
    unchanged and Alpine's bindings inside it keep working.
--}}
<div id="print-sheet" class="hidden"></div>

@once
    @push('scripts')
        <script>
            (function () {
                let home = null;
                let moved = null;

                /*
                 * The container has to be a child of <body> itself: the print
                 * rule hides body's other children, and a sheet nested inside
                 * the layout would have its own ancestor hidden out from under
                 * it — printing nothing at all. Blade cannot place it there
                 * from inside a page, so it is lifted on load.
                 */
                document.addEventListener('DOMContentLoaded', function () {
                    const sheet = document.getElementById('print-sheet');

                    if (sheet && sheet.parentElement !== document.body) {
                        document.body.appendChild(sheet);
                    }
                });

                /*
                 * An A4 bill, laid out page by page: as many items as fit
                 * above the warranty and the signature, which stand at the
                 * foot of every page. Measured rather than left to the
                 * browser, which prints a tall repeated foot over the items.
                 * Copies are laid out; the bill on screen is not touched.
                 */
                function a4Pages(bill, sheet) {
                    const part = (name) => bill.querySelector('[data-a4="' + name + '"]');
                    const items = part('items');
                    const pages = [];
                    let body = null;
                    let rows = null;

                    const turn = (withHead) => {
                        const page = bill.cloneNode(false);
                        page.classList.add('a4-page');
                        body = document.createElement('div');
                        body.className = 'a4-body';
                        page.append(body, part('foot').cloneNode(true));
                        sheet.appendChild(page);
                        pages.push(page);

                        if (withHead) body.appendChild(part('head').cloneNode(true));

                        const table = items.cloneNode(false);
                        rows = document.createElement('tbody');
                        table.append(items.tHead.cloneNode(true), rows);
                        body.appendChild(table);
                    };
                    const full = () => body.scrollHeight > body.clientHeight;

                    // Measured out of sight, at the size letters print at: a page
                    // of paper is narrow, and the screen's text grows with its width.
                    const root = document.documentElement;
                    const size = root.style.fontSize;
                    root.style.fontSize = '15px';
                    sheet.style.cssText = 'display:block;position:absolute;left:-10000px;top:0;width:210mm';

                    turn(true);

                    for (const row of items.tBodies[0].rows) {
                        rows.appendChild(row.cloneNode(true));

                        if (full() && rows.rows.length > 1) {
                            const over = rows.lastElementChild;
                            over.remove();
                            turn(false);
                            rows.appendChild(over);
                        }
                    }

                    // The totals stay together, and never on a page with no item.
                    const close = () => {
                        const added = [items.tFoot.cloneNode(true), part('totals').cloneNode(true)];
                        rows.parentNode.appendChild(added[0]);
                        body.appendChild(added[1]);

                        return added;
                    };
                    const added = close();

                    if (full() && rows.rows.length > 1) {
                        added.forEach((el) => el.remove());
                        const last = rows.lastElementChild;
                        last.remove();
                        turn(false);
                        rows.appendChild(last);
                        close();
                    }

                    if (pages.length > 1) {
                        pages.forEach((page, i) => {
                            page.querySelector('[data-a4="page"]').textContent =
                                (bill.dataset.reference || '') + ' · Page ' + (i + 1) + ' of ' + pages.length;
                        });
                    }

                    sheet.style.cssText = '';
                    root.style.fontSize = size;
                }

                /** Moves the one printable slip out, prints, and puts it back. */
                window.printSlip = function () {
                    const slip = document.querySelector('.print-area');
                    const sheet = document.getElementById('print-sheet');

                    if (! slip || ! sheet) {
                        window.print();
                        return;
                    }

                    const bill = slip.querySelector('.a4-slip');

                    if (bill) {
                        sheet.replaceChildren();
                        a4Pages(bill, sheet);
                        window.print();
                        return;
                    }

                    // Remembered precisely, so it returns to the same position
                    // among its siblings rather than to the end of its parent.
                    home = { parent: slip.parentNode, next: slip.nextSibling };
                    moved = slip;
                    sheet.appendChild(slip);

                    window.print();
                };

                // Chrome fires this once the dialog closes, whether the job was
                // sent or cancelled — either way the page has to be whole again.
                window.addEventListener('afterprint', function () {
                    document.querySelectorAll('#print-sheet .a4-page').forEach((page) => page.remove());

                    if (moved && home) {
                        home.parent.insertBefore(moved, home.next);
                    }

                    moved = null;
                    home = null;
                });
            })();
        </script>
    @endpush
@endonce
