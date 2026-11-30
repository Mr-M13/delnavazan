<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\View\TeacherWorkspaceView;
use Delnavazan\Platform\Core\Application\TeacherWorkspaceReadService;

/** One consolidated Teachers workspace: directory, full profile and onboarding. */
final class TeacherWorkspaceController {
    public static function screen(): void {
        if (!current_user_can(Menu::TEACHER_OPERATIONS_CAP) && !current_user_can(Menu::TEACHER_ONBOARDING_CAP)) {
            wp_die('Forbidden', 403);
        }
        $read = new TeacherWorkspaceReadService();
        echo '<div class="wrap dzn-teachers-admin">';
        TeacherWorkspaceView::render($read, 'dzn-teachers-menu');
        echo '</div>';
        self::script();
    }

    private static function script(): void {
        echo '<script>(function(){if(window.dznTeacherWorkspace)return;window.dznTeacherWorkspace=true;document.addEventListener("input",function(event){var input=event.target.closest(".dzn-tw-account-search");if(!input)return;var form=input.closest("form");if(!form)return;var select=form.querySelector(".dzn-tw-account-select");if(!select)return;var query=input.value.trim().toLocaleLowerCase();Array.prototype.forEach.call(select.options,function(option,index){option.hidden=index>0&&query!==""&&option.textContent.toLocaleLowerCase().indexOf(query)===-1;});});})();</script>';
        // Weekly availability editor: add, remove, clear and repeat rows locally, so
        // an operator arranges the whole week (and every day from one day) before the
        // single submit. Nothing here talks to the server.
        echo '<script>(function(){if(window.dznAvailabilityEditor)return;window.dznAvailabilityEditor=true;'
            . 'function rows(form){return form.querySelector("[data-dzn-availability-rows]");}'
            . 'function list(form){var body=rows(form);return body?body.querySelectorAll("[data-dzn-availability-row]"):[];}'
            . 'function clone(form){var body=rows(form);var first=body?body.querySelector("[data-dzn-availability-row]"):null;return first?first.cloneNode(true):null;}'
            . 'function renumber(form){Array.prototype.forEach.call(list(form),function(row,index){var select=row.querySelector("select");if(select)select.name="windows["+index+"][weekday]";var times=row.querySelectorAll("input[type=time]");if(times[0])times[0].name="windows["+index+"][from]";if(times[1])times[1].name="windows["+index+"][to]";});}'
            . 'function blank(row){Array.prototype.forEach.call(row.querySelectorAll("input[type=time]"),function(input){input.value="";});return row;}'
            . 'document.addEventListener("click",function(event){var button=event.target.closest("[data-dzn-availability-add],[data-dzn-availability-fill],[data-dzn-availability-clear],[data-dzn-availability-remove]");if(!button)return;var form=button.closest("[data-dzn-availability-form]");if(!form)return;var body=rows(form);if(!body)return;'
            . 'if(button.matches("[data-dzn-availability-add]")){event.preventDefault();var added=clone(form);if(added){body.appendChild(blank(added));renumber(form);}return;}'
            . 'if(button.matches("[data-dzn-availability-remove]")){event.preventDefault();var target=button.closest("[data-dzn-availability-row]");if(!target)return;if(list(form).length>1){body.removeChild(target);}else{blank(target);}renumber(form);return;}'
            . 'if(button.matches("[data-dzn-availability-clear]")){event.preventDefault();Array.prototype.forEach.call(list(form),function(row){body.removeChild(row);});var fresh=clone(form);if(fresh){body.appendChild(blank(fresh));}renumber(form);return;}'
            . 'if(button.matches("[data-dzn-availability-fill]")){event.preventDefault();var first=list(form)[0];if(!first)return;var times=first.querySelectorAll("input[type=time]");if(!times[0]||!times[1]||times[0].value===""||times[1].value===""){return;}var fromValue=times[0].value;var toValue=times[1].value;var day=clone(form);if(!day)return;Array.prototype.forEach.call(list(form),function(row){body.removeChild(row);});for(var weekday=1;weekday<=7;weekday++){var row=day.cloneNode(true);var select=row.querySelector("select");if(select)select.value=String(weekday);var pair=row.querySelectorAll("input[type=time]");if(pair[0])pair[0].value=fromValue;if(pair[1])pair[1].value=toValue;body.appendChild(row);}renumber(form);return;}'
            . '});})();</script>';
    }
}
