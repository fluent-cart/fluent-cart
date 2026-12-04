import Menu from './Searchables/Menu.js'
import Actions from './Searchables/Actions.js'
import Settings from './Searchables/Settings.js'
import Shortcuts from './Searchables/Shortcuts.js'
import Permission from "@/utils/permission/Permission";

const SearchDataGroup = {
    'Menu': Menu,
    'Actions': Actions,
    'Settings': Settings,
    'Shortcuts': Shortcuts,
};

const SearchData = [];
Object.entries(SearchDataGroup).forEach(([key, items]) => {
    items.forEach((item, index) => {
        SearchData.push({
            ...item,
            id: `${key.toString().toLowerCase()}-${index}`,
            group: [key]
        });
    });
});

// Same check as the route guard, so search never lists a page the user cannot open.
export const openableSearchData = (router) => SearchData.filter((item) => {
    if (!item.path) {
        return true;
    }
    const {permission, permissionType} = router.resolve(item.path).meta;
    return !permission || Permission.resolve({permission, permissionType});
});

export default SearchData;